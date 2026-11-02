<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardApprovalsAction;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardWorkAction;
use Capell\PublishingStudio\Enums\ReviewDecisionEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardApprovalsDataProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('separates assigned pages from shared reviews and keeps totals independent of the preview limit', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $assigned = Workspace::factory()->inReview()->create(['submitted_at' => now()->subHour()]);
    Page::withoutEvents(fn () => Page::factory()->count(3)->create(['site_id' => $site->id, 'workspace_id' => $assigned->id]));
    WorkspaceReviewAssignment::factory()->create([
        'workspace_id' => $assigned->id,
        'reviewer_type' => $actor->getMorphClass(),
        'reviewer_id' => $actor->id,
    ]);
    $shared = Workspace::factory()->inReview()->create();
    Page::withoutEvents(fn () => Page::factory()->count(2)->create(['site_id' => $site->id, 'workspace_id' => $shared->id]));
    WorkspaceReviewAssignment::factory()->create(['workspace_id' => $shared->id]);
    $someoneElse = Workspace::factory()->inReview()->create();
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $someoneElse->id]));
    $other = $this->createUser();
    WorkspaceReviewAssignment::factory()->create([
        'workspace_id' => $someoneElse->id,
        'reviewer_type' => $other->getMorphClass(),
        'reviewer_id' => $other->id,
    ]);

    $data = BuildDashboardApprovalsAction::run($actor, $site->id, 1);

    expect($data->available)->toBeTrue()
        ->and($data->canReview)->toBeTrue()
        ->and($data->hasReviewed)->toBeFalse()
        ->and($data->assignedReviewCount)->toBe(1)
        ->and($data->teamReviewCount)->toBe(1)
        ->and($data->items)->toHaveCount(1)
        ->and($data->items[0]->siteName)->toBe($site->name)
        ->and($data->items[0]->reviewUrl)->toContain('/compare')->toContain('site_id=')
        ->and($data->assignedReviewUrl)->toContain('dashboard_scope')->toContain('site_id');
});

it('does not expose approvals or query review records to a user without review permission', function (): void {
    $actor = $this->createUser();
    $this->actingAs($actor);
    DB::enableQueryLog();

    $data = BuildDashboardApprovalsAction::run($actor, null, 5);

    $reviewQueries = collect(DB::getQueryLog())->filter(
        fn (array $query): bool => str_contains($query['query'], (new WorkspaceReviewAssignment)->getTable()),
    );
    DB::disableQueryLog();

    expect($data->canReview)->toBeFalse()
        ->and($data->items)->toBe([])
        ->and($data->assignedReviewCount)->toBe(0)
        ->and($data->teamReviewCount)->toBe(0)
        ->and($reviewQueries)->toBeEmpty();
});

it('scopes direct review rows and totals to the selected site and remembers completed reviews', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $sites = Site::factory()->count(2)->create();
    foreach ($sites as $site) {
        $workspace = Workspace::factory()->inReview()->create();
        Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
        WorkspaceReviewAssignment::factory()->create([
            'workspace_id' => $workspace->id,
            'reviewer_type' => $actor->getMorphClass(),
            'reviewer_id' => $actor->id,
        ]);
    }
    WorkspaceReviewAssignment::factory()->create([
        'reviewer_type' => $actor->getMorphClass(),
        'reviewer_id' => $actor->id,
        'decision' => ReviewDecisionEnum::Approved,
        'decided_at' => now(),
    ]);

    $data = BuildDashboardApprovalsAction::run($actor, $sites[0]->id, 5);

    expect($data->assignedReviewCount)->toBe(1)
        ->and($data->items)->toHaveCount(1)
        ->and($data->items[0]->siteId)->toBe($sites[0]->id)
        ->and($data->hasReviewed)->toBeTrue();
});

it('does not expose a directly assigned workspace containing a foreign site', function (): void {
    Role::findOrCreate('admin', 'web');
    $actor = $this->createUserWithRole('admin');
    foreach (['approve_workspace', 'ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $north = Site::factory()->create();
    $south = Site::factory()->create();
    DB::table('model_has_roles')->where('model_type', $actor->getMorphClass())->where('model_id', $actor->id)->update(['team_id' => $north->id]);
    $actor->unsetRelation('roles');
    $this->actingAs($actor);
    $workspace = Workspace::factory()->inReview()->create();
    foreach ([$north, $south] as $site) {
        Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    }
    WorkspaceReviewAssignment::factory()->create([
        'workspace_id' => $workspace->id,
        'reviewer_type' => $actor->getMorphClass(),
        'reviewer_id' => $actor->id,
    ]);

    $allowed = Workspace::factory()->inReview()->create();
    $allowedPage = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $north->id, 'workspace_id' => $allowed->id]));
    WorkspaceReviewAssignment::factory()->create([
        'workspace_id' => $allowed->id,
        'reviewer_type' => $actor->getMorphClass(),
        'reviewer_id' => $actor->id,
    ]);

    $data = BuildDashboardApprovalsAction::run($actor, $north->id, 5);

    expect($data->canReview)->toBeTrue()
        ->and($data->items)->toHaveCount(1)
        ->and($data->items[0]->pageId)->toBe($allowedPage->id)
        ->and($data->assignedReviewCount)->toBe(1)
        ->and($data->teamReviewCount)->toBe(0);
});

it('binds the optional approval bridge when the foundation contract is available', function (): void {
    expect(get_class(app()->make(DashboardApprovalsDataProvider::class)))->toBe(WorkspaceDashboardApprovalsDataProvider::class);
});

it('retains authorised assigned reviews outside the preview and drops them after the decision', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $pages = [];
    $assignments = [];
    foreach ([1, 2] as $days) {
        $workspace = Workspace::factory()->inReview()->create(['publish_at' => now()->addDays($days)]);
        $pages[] = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
        $assignments[] = WorkspaceReviewAssignment::factory()->create([
            'workspace_id' => $workspace->id, 'reviewer_type' => $actor->getMorphClass(), 'reviewer_id' => $actor->id,
        ]);
    }
    $data = BuildDashboardApprovalsAction::run($actor, $site->id, 1, null, [$pages[1]->id]);
    expect($data->assignedReviewCount)->toBe(2)->and(collect($data->items)->pluck('pageId')->all())->toBe([$pages[0]->id, $pages[1]->id]);
    $assignments[1]->update(['decision' => ReviewDecisionEnum::Approved, 'decided_at' => now()]);
    $data = BuildDashboardApprovalsAction::run($actor, $site->id, 1, null, [$pages[1]->id]);
    expect($data->assignedReviewCount)->toBe(1)->and(collect($data->items)->pluck('pageId')->all())->toBe([$pages[0]->id]);
});

it('checks review grants in each assigned site and drops revoked retained reviews', function (): void {
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();
    try {
        $actor = $this->createUser();
        $this->actingAs($actor);
        $sites = Site::factory()->count(2)->create();
        $registrar->setPermissionsTeamId($sites[0]->id);
        $reviewer = Role::findOrCreate('dashboard-site-reviewer', 'web');
        foreach (['approve_workspace', 'ViewAny:Workspace', 'View:Workspace', 'ViewAny:Page', 'View:Page'] as $permission) {
            $reviewer->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $actor->assignRoleForSite($sites[0], 'dashboard-site-reviewer');
        $registrar->setPermissionsTeamId($sites[1]->id);
        $observer = Role::findOrCreate('dashboard-review-observer', 'web');
        $actor->assignRoleForSite($sites[1], 'dashboard-review-observer');
        $pages = [];
        foreach ($sites as $site) {
            $workspace = Workspace::factory()->inReview()->create();
            $pages[] = Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
            WorkspaceReviewAssignment::factory()->create([
                'workspace_id' => $workspace->id, 'reviewer_type' => $actor->getMorphClass(), 'reviewer_id' => $actor->id,
            ]);
        }
        $data = BuildDashboardApprovalsAction::run($actor, null, 10, null, [$pages[1]->id]);
        expect($data->assignedReviewCount)->toBe(1)->and($data->assignedReviewUrl)->toBeNull()->and($data->teamReviewUrl)->toBeNull()->and(collect($data->items)->pluck('pageId')->all())->toBe([$pages[0]->id])
            ->and($registrar->getPermissionsTeamId())->toBe($sites[1]->id);
        $actor->removeRoleForSite($sites[0], 'dashboard-site-reviewer');
        expect(BuildDashboardApprovalsAction::run($actor, null, 10, null, [$pages[0]->id])->items)->toBe([]);
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});

it('probes review capability without reading queue or history', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $data = BuildDashboardApprovalsAction::run($this->authenticatedUser(), $site->id, 0);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($data->canReview)->toBeTrue()->and($data->items)->toBe([])
        ->and($queries->filter(fn (mixed $sql): bool => is_string($sql) && preg_match('/from [\"`\[]?workspace_(review_assignments|approvals)/i', $sql) === 1))->toBeEmpty();
});

it('returns unavailable if the approval audit table is missing', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    Schema::drop((new WorkspaceApproval)->getTable());
    expect(BuildDashboardApprovalsAction::run($this->authenticatedUser(), $site->id, 5)->available)->toBeFalse()
        ->and(BuildDashboardWorkAction::run($this->authenticatedUser(), $site->id, 5)->available)->toBeFalse();
});

it('counts a multi-page review once and matches its inherited language in the workspace queue', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    $language = Language::factory()->create(['code' => 'fr', 'locale' => 'fr_FR']);
    $workspace = Workspace::factory()->inReview()->create();
    $source = Page::withoutEvents(fn () => Page::factory()->withTranslations($language)->create(['site_id' => $site->id]));
    $draft = (new CopyOnWriteAction)->cloneForEdit($source, $workspace);
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    WorkspaceReviewAssignment::factory()->create(['workspace_id' => $workspace->id, 'reviewer_type' => $actor->getMorphClass(), 'reviewer_id' => $actor->id]);

    $result = BuildDashboardApprovalsAction::run($actor, $site->id, 10, 'fr');
    expect($result->assignedReviewCount)->toBe(1)->and($result->items)->toHaveCount(1)->and($result->items[0]->pageId)->toBe($draft->id);
    Livewire::test(ManagePublishingStudio::class)
        ->filterTable('dashboard_scope', ['site_id' => $site->id, 'language' => 'fr'])
        ->assertCanSeeTableRecords([$workspace]);
});
