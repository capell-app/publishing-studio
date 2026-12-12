<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\BuildReleaseWorkspaceReadinessAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardActivityContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardAttentionContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPublishingContributor;
use Capell\PublishingStudio\Tests\Fixtures\Autoload\FixtureFailingCheck;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('reports only current failed publishes and missed review deadlines as urgent', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $overdue = Workspace::factory()->inReview()->create(['publish_at' => now()->subDay()]);
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $overdue->id]));
    $upcoming = Workspace::factory()->inReview()->create(['publish_at' => now()->addDay()]);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $upcoming->id]));
    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Publish, 'state' => SchedulerEventStateEnum::Failed,
        'source_type' => $overdue->getMorphClass(), 'source_id' => $overdue->id,
        'workspace_id' => $overdue->id, 'site_id' => $site->id,
        'scheduled_for' => $overdue->publish_at, 'idempotency_key' => 'dashboard-failed',
        'last_failure_message' => 'secret diagnostic',
    ]);
    $items = resolve(WorkspaceDashboardAttentionContributor::class)->build($actor, $site->id, 'missing-language');
    expect($items)->toHaveCount(2)->and(collect($items)->pluck('pageId')->unique()->all())->toBe([$page->id])
        ->and(collect($items)->pluck('description')->implode(' '))->not->toContain('secret diagnostic');
    $event->update(['state' => SchedulerEventStateEnum::Executed]);
    $overdue->update(['publish_at' => now()->addDays(2)]);
    expect(collect(resolve(WorkspaceDashboardAttentionContributor::class)->build($actor, $site->id, null))->filter(fn ($item): bool => $item->urgent))->toBeEmpty();
});

it('includes upcoming workspaces and human review audit events without raw notes', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['publish_at' => now()->addDay()]);
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    WorkspaceApproval::factory()->create([
        'workspace_id' => $workspace->id, 'actionable_type' => $actor->getMorphClass(), 'actionable_id' => $actor->id,
        'action' => WorkspaceApprovalActionEnum::Submitted, 'notes' => 'private notes',
    ]);
    WorkspaceApproval::factory()->create([
        'workspace_id' => $workspace->id, 'actionable_type' => null, 'actionable_id' => null,
        'action' => WorkspaceApprovalActionEnum::Approved,
    ]);
    RecordPublishingRevisionAction::run($page->getMorphClass(), $page->id, $page->uuid, PublishingRevisionEventEnum::Published, null, [], $workspace, null, $actor);
    RecordPublishingRevisionAction::run($page->getMorphClass(), $page->id, $page->uuid, PublishingRevisionEventEnum::Restored, null, [], $workspace, null, $actor);
    $publishing = resolve(WorkspaceDashboardPublishingContributor::class)->build($actor, $site->id, null);
    $activity = resolve(WorkspaceDashboardActivityContributor::class)->build($actor, $site->id, null, 10);
    expect($publishing)->toHaveCount(1)->and($publishing[0]->pageId)->toBe($page->id)
        ->and($activity)->toHaveCount(1)->and(collect($activity)->pluck('eventLabel')->all())->toContain('submitted for review')
        ->and(json_encode($activity, JSON_THROW_ON_ERROR))->not->toContain('private notes');
});

it('retains an authorised review event beyond the newest limit', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create();
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $older = WorkspaceApproval::factory()->create([
        'workspace_id' => $workspace->id, 'actionable_type' => $actor->getMorphClass(), 'actionable_id' => $actor->id,
        'action' => WorkspaceApprovalActionEnum::Submitted, 'created_at' => now()->subHour(),
    ]);
    WorkspaceApproval::factory()->create([
        'workspace_id' => $workspace->id, 'actionable_type' => $actor->getMorphClass(), 'actionable_id' => $actor->id,
        'action' => WorkspaceApprovalActionEnum::Approved, 'created_at' => now(),
    ]);
    $provider = resolve(WorkspaceDashboardActivityContributor::class);
    $all = $provider->build($actor, $site->id, null, 10);
    $matched = collect($all)->first(fn ($item): bool => $item->key === 'workspace-review-' . $older->id);
    if ($matched === null) {
        throw new RuntimeException('Expected the original review event.');
    }
    $oldKey = $matched->key;
    expect($oldKey)->not->toBe('');
    $result = $provider->build($actor, $site->id, null, 1, [$oldKey]);
    expect($result)->toHaveCount(2)->and(collect($result)->pluck('key')->all())->toContain($oldKey);
    $older->delete();
    expect(collect($provider->build($actor, $site->id, null, 1, [$oldKey]))->pluck('key')->all())->not->toContain($oldKey);
});

it('shows each workspace review once and limits audit retrieval independently of page count', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['name' => 'Spring launch']);
    Page::withoutEvents(fn () => Page::factory()->count(3)->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    foreach (range(1, 6) as $index) {
        WorkspaceApproval::factory()->create([
            'workspace_id' => $workspace->id, 'actionable_type' => $actor->getMorphClass(), 'actionable_id' => $actor->id,
            'action' => WorkspaceApprovalActionEnum::Submitted, 'created_at' => now()->subMinutes($index),
        ]);
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $items = resolve(WorkspaceDashboardActivityContributor::class)->build($actor, $site->id, null, 2);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    $reviewQueries = $queries->filter(fn (mixed $query): bool => is_string($query) && str_contains($query, 'workspace_approvals') && str_contains($query, 'actionable_type'));
    expect($items)->toHaveCount(2)->and(collect($items)->pluck('title')->unique()->all())->toBe(['Spring launch'])
        ->and(collect($items)->pluck('key')->unique()->count())->toBe(2)
        ->and($reviewQueries)->toHaveCount(2)->and($reviewQueries->every(fn (string $query): bool => str_contains($query, 'limit 2')))->toBeTrue();
});

it('shows a real publish revision after the page has left its workspace', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    $site = Site::factory()->create();
    $page = Page::factory()->withTranslations()->create(['name' => 'Published before', 'site_id' => $site->id]);
    $draft = SaveRecordDraftAction::run($page, ['name' => 'Published after'], $actor);
    $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($draft->workspace->id), $actor, bypassWindow: true, bypassChecks: true);
    $published = Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->firstOrFail();
    $items = resolve(WorkspaceDashboardActivityContributor::class)->build($actor, $site->id, null, 10);
    $item = collect($items)->first(fn ($item): bool => $item->eventLabel === 'published');
    expect($item)->not->toBeNull()->and($item?->pageId)->toBe($published->id)
        ->and($item?->title)->toBe('Published after')->and($item?->url)->not->toContain('/compare');
});

it('checks workspace publish blockers at the planned time without treating pending review as a failure', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create([
        'publish_at' => now()->addDays(2), 'embargo_until' => now()->addDays(3),
    ]);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);
    $item = resolve(WorkspaceDashboardPublishingContributor::class)->build($actor, $site->id, null)[0];
    $attention = collect(resolve(WorkspaceDashboardAttentionContributor::class)->build($actor, $site->id, null))->first(fn ($entry): bool => $entry->pageId === $item->pageId && ! $entry->urgent);
    expect($attention)->not->toBeNull()->and($attention?->url)->toBe($item->url)
        ->and($item->readiness)->toBe('blocked')->and($item->reasons)->toContain('Publication checks need attention')
        ->and(json_encode($item->reasons, JSON_THROW_ON_ERROR))->not->toContain('oh no something broke');
    config()->set('capell.publishing-studio.publish_checks', []);
    $workspace->update(['embargo_until' => now()->addDay()]);
    $readiness = BuildReleaseWorkspaceReadinessAction::run(
        $workspace->fresh(),
        canBypassReleaseWindow: true,
        allowPendingReview: true,
        effectiveAt: $workspace->publish_at,
    );
    expect(collect($readiness->blockingIssues)->filter(fn (string $issue): bool => str_contains(strtolower($issue), 'embargo')))->toBeEmpty()
        ->and(collect($readiness->blockingIssues)->filter(fn (string $issue): bool => str_contains(strtolower($issue), 'approved')))->toBeEmpty();
});

it('keeps authorised review and publish history visible to a different site editor after publication', function (): void {
    $this->actingAsAdmin();
    $publisher = $this->authenticatedUser();
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $page = Page::factory()->withTranslations()->create(['site_id' => $site->id]);
    $draft = SaveRecordDraftAction::run($page, ['name' => 'Published history'], $publisher);
    $approval = WorkspaceApproval::factory()->create([
        'workspace_id' => $draft->workspace->id, 'actionable_type' => $publisher->getMorphClass(), 'actionable_id' => $publisher->id,
        'action' => WorkspaceApprovalActionEnum::Submitted, 'created_at' => now()->subMinute(),
    ]);
    $approved = WorkspaceApproval::factory()->create([
        'workspace_id' => $draft->workspace->id, 'actionable_type' => $publisher->getMorphClass(), 'actionable_id' => $publisher->id,
        'action' => WorkspaceApprovalActionEnum::Approved, 'created_at' => now()->subSeconds(30),
    ]);
    $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($draft->workspace->id), $publisher, bypassWindow: true, bypassChecks: true);
    // Live pages the publisher put up on both sites, for the mixed workspace below.
    $localPage = Page::factory()->create(['site_id' => $site->id, 'workspace_id' => 0]);
    $foreignPage = Page::factory()->create(['site_id' => $otherSite->id, 'workspace_id' => 0]);
    $viewer = $this->createUser();
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();
    try {
        $registrar->setPermissionsTeamId($site->id);
        $role = Role::findOrCreate('dashboard-history-editor', 'web');
        foreach (['ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page', 'ViewAny:Activity', 'View:Activity'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $viewer->assignRoleForSite($site, 'dashboard-history-editor');
        $this->actingAs($viewer);
        $provider = resolve(WorkspaceDashboardActivityContributor::class);
        $items = $provider->build($viewer, $site->id, null, 1, ['workspace-review-' . $approval->id, 'workspace-review-' . $approved->id]);
        expect(collect($items)->pluck('eventLabel')->all())->toContain('submitted for review', 'approved', 'published')
            ->and(collect($items)->pluck('url')->filter(fn ($url): bool => is_string($url) && str_contains($url, '/compare')))->toBeEmpty()
            ->and($provider->build($viewer, $otherSite->id, null, 10, ['workspace-review-' . $approval->id]))->toBe([]);
        $mixed = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Published, 'created_by' => $publisher->id]);
        $mixedRevision = RecordPublishingRevisionAction::run($localPage->getMorphClass(), $localPage->id, $localPage->uuid, PublishingRevisionEventEnum::Published, null, [], $mixed, null, $publisher);
        RecordPublishingRevisionAction::run($foreignPage->getMorphClass(), $foreignPage->id, $foreignPage->uuid, PublishingRevisionEventEnum::Published, null, [], $mixed, null, $publisher);
        $mixedKey = 'workspace-publish-' . $mixedRevision->id;
        expect(collect($provider->build($viewer, $site->id, null, 10, [$mixedKey]))->pluck('key')->all())->not->toContain($mixedKey);
        $viewer->removeRoleForSite($site, 'dashboard-history-editor');
        expect($provider->build($viewer, $site->id, null, 10, ['workspace-review-' . $approval->id]))->toBe([]);
        $limited = Role::findOrCreate('dashboard-history-limited', 'web');
        foreach (['ViewAny:Workspace', 'ViewAny:Page', 'View:Page', 'ViewAny:Activity', 'View:Activity'] as $permission) {
            $limited->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $viewer->assignRoleForSite($site, 'dashboard-history-limited');
        expect($provider->build($viewer, $site->id, null, 10, ['workspace-review-' . $approval->id]))->toBe([]);
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});
