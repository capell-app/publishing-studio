<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests;

use Capell\Admin\Data\Dashboard\DashboardAttentionRecoveryCandidateData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardAttentionRecoveryContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPublishingContributor;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('verifies review recovery without confusing missing access or unrelated keys with resolution', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['publish_at' => now()->subDay()]);
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-' . $workspace->id . '-' . $page->id . '-missed_review', 'observed', $site->id, $page->id, null);
    $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse();
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    expect($verifier->isRecovered($actor, $candidate))->toBeTrue()
        ->and($verifier->isRecovered($this->createUser(), $candidate))->toBeFalse()
        ->and($verifier->isRecovered($actor, new DashboardAttentionRecoveryCandidateData($candidate->key, 'observed', Site::factory()->create()->id, $page->id, null)))->toBeFalse()
        ->and($verifier->isRecovered($actor, new DashboardAttentionRecoveryCandidateData('other-contributor', 'observed', $site->id, $page->id, null)))->toBeFalse();
    // Publisher retires live rows through a scoped builder, independently of node deletion guards.
    $deleted = Page::query()->withoutGlobalScopes()->whereKey($page->id)->delete();
    expect($deleted)->toBe(1);
    expect(Page::query()->withoutGlobalScopes()->whereKey($page->id)->value('deleted_at'))->not->toBeNull();
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse();
});

it('requires execution evidence for the same failed publication rather than an older successful event', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['publish_at' => now()->subDay()]);
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $attributes = ['event_type' => SchedulerEventTypeEnum::Publish, 'source_type' => $workspace->getMorphClass(), 'source_id' => $workspace->id, 'workspace_id' => $workspace->id, 'site_id' => $site->id];
    SchedulerEvent::query()->create([...$attributes, 'state' => SchedulerEventStateEnum::Executed, 'scheduled_for' => now()->subDays(2), 'idempotency_key' => 'recovery-old-success']);
    $event = SchedulerEvent::query()->create([...$attributes, 'state' => SchedulerEventStateEnum::Failed, 'scheduled_for' => $workspace->publish_at, 'idempotency_key' => 'recovery-current-failure']);
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-' . $workspace->id . '-' . $page->id . '-publish_failed', hash('sha256', $workspace->id . ':' . $page->id . ':publish_failed:' . $workspace->publish_at->toIso8601String()), $site->id, $page->id, null);
    $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse();
    $event->update(['state' => SchedulerEventStateEnum::Executed]);
    expect($verifier->isRecovered($actor, $candidate))->toBeTrue()
        ->and($verifier->isRecovered($actor, new DashboardAttentionRecoveryCandidateData($candidate->key, 'different-publication', $site->id, $page->id, null)))->toBeFalse();
});

it('checks current page and release readiness before confirming a blocked publication recovered', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['publish_at' => now()->addDay()]);
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-readiness-workspace-' . $workspace->id . '-page-' . $page->id, 'observed', $site->id, $page->id, null);
    $language = Language::factory()->create();
    WorkspaceContext::runWith($workspace, function () use ($page, $language, $site): void {
        $page->translations()->create(['language_id' => $language->id, 'title' => 'Ready page']);
        $page->pageUrls()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/ready-recovery', 'status' => true]);
    });
    $workspace->update(['embargo_until' => now()->addDays(2)]);
    $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse();
    $workspace->update(['embargo_until' => null]);
    expect($verifier->isRecovered($actor, $candidate))->toBeTrue()
        ->and(WorkspaceContext::current())->toBeNull()
        ->and(collect(resolve(WorkspaceDashboardPublishingContributor::class)->build($actor, $site->id, null))->firstWhere('pageId', $page->id)?->readiness)->toBe('ready');
    $workspace->update(['publish_at' => now()->subHour()]);
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse();
});

it('retains verified recovery evidence after a real publish moves the page to the live workspace', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $page = Page::factory()->create(['site_id' => $site->id, 'workspace_id' => 0]);
    $draft = SaveRecordDraftAction::run($page, ['name' => 'Recovered publication'], $actor);
    $workspace = $draft->workspace;
    $draftPage = Page::query()->withoutGlobalScopes()->whereKey($draft->record->getKey())->firstOrFail();
    $workspace->update(['status' => WorkspaceStatusEnum::InReview, 'publish_at' => now()->subDay()]);
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-' . $workspace->id . '-' . $draftPage->id . '-missed_review', 'observed', $site->id, $draftPage->id, null, $draftPage->uuid);
    $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
    expect($verifier->isRecovered($actor, $candidate))->toBeFalse()
        ->and($verifier->canViewHistory($actor, $candidate))->toBeTrue();
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($workspace->id), $actor, bypassWindow: true, bypassChecks: true);
    $publishedPage = Page::query()->withoutGlobalScopes()->whereKey($draftPage->id)->firstOrFail();
    expect($publishedPage->workspace_id)->toBe(0)
        ->and($verifier->isRecovered($actor, $candidate))->toBeTrue()
        ->and($verifier->canViewHistory($actor, $candidate))->toBeTrue()
        ->and($verifier->isRecovered($actor, new DashboardAttentionRecoveryCandidateData($candidate->key, 'observed', Site::factory()->create()->id, $draftPage->id, null)))->toBeFalse();
    $second = SaveRecordDraftAction::run($publishedPage, ['name' => 'Published again'], $actor);
    $second->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($second->workspace->id), $actor, bypassWindow: true, bypassChecks: true);
    expect(Page::query()->withoutGlobalScopes()->whereKey($draftPage->id)->firstOrFail()->deleted_at)->not->toBeNull()
        ->and($verifier->isRecovered($actor, $candidate))->toBeTrue()
        ->and($verifier->canViewHistory($actor, $candidate))->toBeTrue();
});

it('hides contributor history after workspace permission is revoked while page access remains', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->inReview()->create();
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-' . $workspace->id . '-' . $page->id . '-missed_review', 'observed', $site->id, $page->id, null);
    $viewer = $this->createUser();
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();
    try {
        $registrar->setPermissionsTeamId($site->id);
        $role = Role::findOrCreate('dashboard-recovery-reviewer', 'web');
        foreach (['ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $viewer->assignRoleForSite($site, 'dashboard-recovery-reviewer');
        $this->actingAs($viewer);
        $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
        $evaluator = resolve(DashboardSiteEvaluator::class);
        expect($verifier->canViewHistory($viewer, $candidate))->toBeTrue()
            ->and($evaluator->allows($viewer, $site->id, fn (): bool => Gate::forUser($viewer)->allows('view', $page)))->toBeTrue();
        $role->revokePermissionTo(['ViewAny:Workspace', 'View:Workspace']);
        $registrar->forgetCachedPermissions();
        $viewer->unsetRelation('roles')->unsetRelation('permissions');
        expect($evaluator->allows($viewer, $site->id, fn (): bool => Gate::forUser($viewer)->allows('view', $page)))->toBeTrue()
            ->and($evaluator->allows($viewer, $site->id, fn (): bool => Gate::forUser($viewer)->allows('viewAny', Workspace::class)))->toBeFalse()
            ->and($verifier->canViewHistory($viewer, $candidate))->toBeFalse();
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});

it('checks each site permission when published recovery spans assigned sites', function (): void {
    $this->actingAsAdmin();
    $publisher = $this->authenticatedUser();
    $sites = Site::factory()->count(2)->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Published, 'created_by' => $publisher->id]);
    $pages = [];
    foreach ($sites as $site) {
        $page = Page::factory()->create(['site_id' => $site->id, 'workspace_id' => 0]);
        RecordPublishingRevisionAction::run($page->getMorphClass(), $page->id, $page->uuid, PublishingRevisionEventEnum::Published, null, [], $workspace, null, $publisher);
        $pages[] = $page;
    }
    $candidate = new DashboardAttentionRecoveryCandidateData('workspace-' . $workspace->id . '-' . $pages[0]->id . '-publish_failed', 'observed', $sites[0]->id, $pages[0]->id, null, $pages[0]->uuid);
    $viewer = $this->createUser();
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();
    try {
        $registrar->setPermissionsTeamId($sites[0]->id);
        $local = Role::findOrCreate('recovery-local-reader', 'web');
        foreach (['ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page'] as $permission) {
            $local->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $viewer->assignRoleForSite($sites[0], 'recovery-local-reader');
        $registrar->setPermissionsTeamId($sites[1]->id);
        $other = Role::findOrCreate('recovery-other-reader', 'web');
        $viewer->assignRoleForSite($sites[1], 'recovery-other-reader');
        $this->actingAs($viewer);
        $verifier = resolve(WorkspaceDashboardAttentionRecoveryContributor::class);
        expect($verifier->canViewHistory($viewer, $candidate))->toBeFalse();
        foreach (['ViewAny:Page', 'View:Page'] as $permission) {
            $other->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $registrar->forgetCachedPermissions();
        $viewer->unsetRelation('roles')->unsetRelation('permissions');
        expect($verifier->canViewHistory($viewer, $candidate))->toBeTrue();
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});
