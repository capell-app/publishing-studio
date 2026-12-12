<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Admin\Feature\Actions\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardPageLanguageMatcher;
use Capell\Admin\Contracts\Dashboard\DashboardWorkDataProvider;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardWorkAction;
use Capell\PublishingStudio\Actions\Dashboard\ScopeWorkspaceReviewQueueAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPageLanguageMatcher;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardWorkDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspacePageLanguages;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('shows owned work and requested changes without including submitted reviews or another owners drafts', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $ordinary = Workspace::factory()->open()->create(['created_by' => $actor->id]);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $ordinary->id]));
    $changes = Workspace::factory()->open()->create(['created_by' => $actor->id]);
    $changedPage = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $changes->id]));
    WorkspaceApproval::factory()->create(['workspace_id' => $changes->id, 'action' => WorkspaceApprovalActionEnum::ChangesRequested]);
    $submitted = Workspace::factory()->inReview()->create(['created_by' => $actor->id]);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $submitted->id]));
    $otherOwner = $this->createUser();
    $other = Workspace::factory()->open()->create(['created_by' => $otherOwner->id]);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $other->id]));

    $data = BuildDashboardWorkAction::run($actor, $site->id, 1);

    expect($data->available)->toBeTrue()
        ->and($data->total)->toBe(2)
        ->and($data->items)->toHaveCount(1)
        ->and($data->items[0]->pageId)->toBe($changedPage->id)
        ->and($data->items[0]->reason)->toBe('changes_requested');
});

it('returns no work to an actor without content permissions', function (): void {
    $actor = $this->createUser();

    expect(BuildDashboardWorkAction::run($actor, null, 5)->items)->toBe([]);
});

it('provides distinct assigned and shared review lists without duplicate workspaces', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $other = $this->createUser();
    $direct = Workspace::factory()->inReview()->create();
    $this->signOff($direct, $other);
    $shared = Workspace::factory()->inReview()->create();
    $this->signOff($shared, $actor);
    $this->signOff($shared, $other);
    Workspace::factory()->approved()->create();

    $assignedIds = ScopeWorkspaceReviewQueueAction::run(Workspace::query(), $actor, 'assigned')->pluck('id')->all();
    $sharedIds = ScopeWorkspaceReviewQueueAction::run(Workspace::query(), $actor, 'shared')->pluck('id')->all();

    expect($assignedIds)->toBe([$direct->id])
        ->and($sharedIds)->toBe([$shared->id]);
});

it('treats a sign-off from an earlier review round as awaiting the reviewer again', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $workspace = Workspace::factory()->inReview()->create();
    $this->signOff($workspace, $actor);
    $workspace->submitForApproval($this->createUser());

    $assigned = ScopeWorkspaceReviewQueueAction::run(Workspace::query(), $actor, 'assigned')->pluck('id')->all();
    $shared = ScopeWorkspaceReviewQueueAction::run(Workspace::query(), $actor, 'shared')->pluck('id')->all();

    expect($assigned)->toBe([$workspace->id])->and($shared)->toBe([]);
});

it('binds the scoped personal-work bridge without replacing the legacy queue', function (): void {
    expect(get_class(app()->make(DashboardWorkDataProvider::class)))->toBe(WorkspaceDashboardWorkDataProvider::class);
});

it('retains authorised work beyond the preview limit without changing the total', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    config()->set('capell-admin.dashboard.work_first.site_timezones.' . $site->uuid, 'Europe/London');
    $first = Workspace::factory()->open()->create(['created_by' => $actor->id, 'publish_at' => now()->addDay()]);
    $second = Workspace::factory()->open()->create(['created_by' => $actor->id, 'publish_at' => now()->addDays(2)]);
    $firstPage = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $first->id]));
    $secondPage = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $second->id]));

    $data = BuildDashboardWorkAction::run($actor, $site->id, 1, null, [$secondPage->id]);
    expect($data->total)->toBe(2)->and(collect($data->items)->pluck('pageId')->all())->toBe([$firstPage->id, $secondPage->id])
        ->and($data->listUrl)->toContain('created_by')->toContain('status')
        ->and($data->items[0]->timezone)->toBe('Europe/London')
        ->and($data->items[0]->deadline)->toBe($first->publish_at->setTimezone('Europe/London')->toIso8601String());
    $second->forceFill(['created_by' => $this->createUser()->id])->save();
    expect(collect(BuildDashboardWorkAction::run($actor, $site->id, 1, null, [$secondPage->id])->items)->pluck('pageId')->all())->toBe([$firstPage->id]);
});

it('checks team permissions per site and rejects mixed-site workspaces', function (): void {
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();
    try {
        $actor = $this->createUser();
        $this->actingAs($actor);
        $sites = Site::factory()->count(2)->create();
        $registrar->setPermissionsTeamId($sites[0]->id);
        $editor = Role::findOrCreate('dashboard-site-editor', 'web');
        foreach (['ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page'] as $permission) {
            $editor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $actor->assignRoleForSite($sites[0], 'dashboard-site-editor');
        $registrar->setPermissionsTeamId($sites[1]->id);
        $observer = Role::findOrCreate('dashboard-site-observer', 'web');
        $actor->assignRoleForSite($sites[1], 'dashboard-site-observer');
        $first = Workspace::factory()->open()->create(['created_by' => $actor->id]);
        $visible = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $sites[0]->id, 'workspace_id' => $first->id]));
        $other = Workspace::factory()->open()->create(['created_by' => $actor->id]);
        Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $sites[1]->id, 'workspace_id' => $other->id]));
        $mixed = Workspace::factory()->open()->create(['created_by' => $actor->id]);
        foreach ($sites as $site) {
            Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $mixed->id]));
        }
        $allSites = BuildDashboardWorkAction::run($actor, null, 10);
        expect(collect($allSites->items)->pluck('pageId')->all())->toBe([$visible->id])->and($allSites->listUrl)->toBeNull()
            ->and($registrar->getPermissionsTeamId())->toBe($sites[1]->id);
        $actor->removeRoleForSite($sites[0], 'dashboard-site-editor');
        expect(BuildDashboardWorkAction::run($actor, null, 10)->items)->toBe([]);
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});

it('filters the workspaces list by site and language on the same page', function (): void {
    $this->actingAsAdmin();
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $language = Language::factory()->create(['code' => 'fr', 'locale' => 'fr_FR']);
    $match = Workspace::factory()->open()->create();
    $wrongSite = Workspace::factory()->open()->create();
    $mixed = Workspace::factory()->open()->create();
    Page::withoutEvents(fn () => Page::factory()->withTranslations($language)->create(['site_id' => $siteA->id, 'workspace_id' => $match->id]));
    Page::withoutEvents(fn () => Page::factory()->withTranslations($language)->create(['site_id' => $siteB->id, 'workspace_id' => $wrongSite->id]));
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $siteA->id, 'workspace_id' => $mixed->id]));
    Page::withoutEvents(fn () => Page::factory()->withTranslations($language)->create(['site_id' => $siteB->id, 'workspace_id' => $mixed->id]));

    Livewire::test(ManagePublishingStudio::class)
        ->filterTable('dashboard_scope', ['site_id' => $siteA->id, 'language' => 'fr'])
        ->assertCanSeeTableRecords([$match])
        ->assertCanNotSeeTableRecords([$wrongSite, $mixed]);
});

it('uses effective workspace translations while retaining the draft page identity', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $english = Language::factory()->create(['code' => 'en', 'locale' => 'en_GB']);
    $workspace = Workspace::factory()->open()->create(['created_by' => $actor->id]);
    $source = Page::withoutEvents(fn () => Page::factory()->withTranslations($english)->create(['site_id' => $site->id]));
    $draft = (new CopyOnWriteAction)->cloneForEdit($source, $workspace);

    $data = BuildDashboardWorkAction::run($actor, $site->id, 10, 'en');
    expect($data->total)->toBe(1)
        ->and($data->items[0]->pageId)->toBe($draft->id);

    (new CopyOnWriteAction)->cloneForDelete($source->translations()->where('language_id', $english->id)->firstOrFail(), $workspace);
    expect(BuildDashboardWorkAction::run($actor, $site->id, 10, 'en', [$draft->id])->items)->toBe([]);
});

it('uses changed and newly added translations without changing live language membership', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $english = Language::factory()->create(['code' => 'en', 'locale' => 'en_GB']);
    $french = Language::factory()->create(['code' => 'fr', 'locale' => 'fr_FR']);
    $workspace = Workspace::factory()->open()->create(['created_by' => $actor->id]);
    $source = Page::withoutEvents(fn () => Page::factory()->withTranslations($english)->create(['site_id' => $site->id]));
    $copy = new CopyOnWriteAction;
    $draft = $copy->cloneForEdit($source, $workspace);
    $translation = $source->translations()->where('language_id', $english->id)->firstOrFail();
    $translation->language_id = $french->id;
    $copy->cloneForEdit($translation, $workspace);
    $newPage = Page::withoutEvents(fn () => Page::factory()->withTranslations($french, ['workspace_id' => $workspace->id])->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));

    $frenchWork = BuildDashboardWorkAction::run($actor, $site->id, 10, 'fr');
    expect(collect($frenchWork->items)->pluck('pageId')->all())->toContain($draft->id, $newPage->id)
        ->and(collect(BuildDashboardWorkAction::run($actor, $site->id, 10, 'en')->items)->pluck('pageId')->all())->not->toContain($draft->id)
        ->and(resolve(WorkspacePageLanguages::class)->matchesLive($source, 'en'))->toBeTrue()
        ->and(resolve(WorkspacePageLanguages::class)->matchesLive($source, 'fr'))->toBeFalse();
});

it('restores the previous workspace when effective language lookup fails', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    $previous = Workspace::factory()->open()->create();
    $workspace = Workspace::factory()->open()->create();
    $page = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    $connection = DB::connection();
    $originalDispatcher = $connection->getEventDispatcher();
    assert($originalDispatcher !== null);
    $dispatcher = new Dispatcher;
    $dispatcher->listen(QueryExecuted::class, function () use ($workspace): void {
        if (WorkspaceContext::current() === $workspace) {
            throw new RuntimeException('lookup failed');
        }
    });
    $connection->setEventDispatcher($dispatcher);
    WorkspaceContext::set($previous);
    /** @var Collection<int, Page> $pages */
    $pages = new Collection([$page]);
    try {
        expect(fn () => resolve(WorkspacePageLanguages::class)->matchingIds($workspace, $pages, 'en'))
            ->toThrow(RuntimeException::class, 'lookup failed');
        expect(WorkspaceContext::current())->toBe($previous);
    } finally {
        WorkspaceContext::clear();
        $connection->setEventDispatcher($originalDispatcher);
    }
});

it('matches retained live and workspace pages in their own language contexts', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $english = Language::factory()->create(['code' => 'en', 'locale' => 'en_GB']);
    $french = Language::factory()->create(['code' => 'fr', 'locale' => 'fr_FR']);
    $workspace = Workspace::factory()->open()->create(['created_by' => $actor->id]);
    $source = Page::withoutEvents(fn () => Page::factory()->withTranslations($english)->create(['site_id' => $site->id]));
    $copy = new CopyOnWriteAction;
    $draft = $copy->cloneForEdit($source, $workspace);
    $translation = $source->translations()->where('language_id', $english->id)->firstOrFail();
    $translation->language_id = $french->id;
    $copy->cloneForEdit($translation, $workspace);
    /** @var WorkspaceDashboardPageLanguageMatcher $matcher */
    $matcher = resolve(DashboardPageLanguageMatcher::class);
    $source = Page::query()->withoutGlobalScopes()->whereKey($source->id)->firstOrFail();
    assert($source instanceof Page);
    assert($draft instanceof Page);

    expect(get_class($matcher))->toBe(WorkspaceDashboardPageLanguageMatcher::class);
    expect($matcher->matches($actor, $source, 'en'))->toBeTrue()
        ->and($matcher->matches($actor, $source, 'fr'))->toBeFalse()
        ->and($matcher->matches($actor, $draft, 'en'))->toBeFalse()
        ->and($matcher->matches($actor, $draft, 'fr'))->toBeTrue()
        ->and($matcher->matches($this->createUser(), $draft, 'fr'))->toBeFalse();
});

it('registers the dashboard scope only when the dashboard site evaluator is available', function (): void {
    $this->actingAsAdmin();
    $table = Livewire::test(ManagePublishingStudio::class);
    $page = $table->instance();
    assert($page instanceof ManagePublishingStudio);
    $filters = $page->getTable()->getFilters();

    expect(array_key_exists('dashboard_scope', $filters))->toBe(class_exists(DashboardSiteEvaluator::class))
        ->and($filters)->toHaveKey('status')
        ->and($filters)->toHaveKey('review_assignment');
});

it('keeps workspace table records scoped to the actor assigned sites', function (): void {
    $actor = $this->createUser();
    $sites = Site::factory()->count(2)->create();
    $role = Role::findOrCreate('workspace-table-site-editor', 'web');
    $actor->assignRoleForSite($sites[0], 'workspace-table-site-editor');
    DB::table('model_has_roles')->where('role_id', $role->id)
        ->where('model_type', $actor->getMorphClass())->where('model_id', $actor->id)
        ->update(['team_id' => $sites[0]->id]);
    $this->actingAs($actor);
    $allowed = Workspace::factory()->open()->create();
    $foreign = Workspace::factory()->open()->create();
    $mixed = Workspace::factory()->open()->create();
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $sites[0]->id, 'workspace_id' => $allowed->id]));
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $sites[1]->id, 'workspace_id' => $foreign->id]));
    foreach ($sites as $site) {
        Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $mixed->id]));
    }

    $visible = WorkspaceResource::getEloquentQuery()->pluck('id')->all();
    expect($visible)->toContain($allowed->id)->not->toContain($foreign->id)->not->toContain($mixed->id);
});
