<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SetWorkspaceSchedulerMetadataAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\ScheduledEventFailedNotification;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\travelTo;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * The scheduler runs with no site open, or with the one somebody has open who presses "Try again". Neither says what the
 * person who planned a publish may do on the site it is for.
 */

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    Notification::fake();
    rolesCountPerSite(true);

    $editor = resolve(RoleTemplatePermissions::class)->permissionsFor(RoleTemplate::Editor);

    foreach (['planner-editor' => $editor, 'planner-releases' => [...$editor, PublishingStudioPermission::PublishWorkspace->value]] as $role => $permissions) {
        Role::findOrCreate($role, 'web')->syncPermissions(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, $permissions));
    }

    $this->site = Site::factory()->create();
    $this->elsewhere = Site::factory()->create();
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    rolesCountPerSite(false);
});

function rolesCountPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    resolve(PermissionRegistrar::class)->teams = $perSite;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

function plannerOn(Site $site, string $role = 'planner-editor'): User
{
    $person = User::factory()->createOne();
    $person->assignRoleForSite($site, $role);

    return $person;
}

/** A page's draft, or a workspace with the page in it, that this person plans for in an hour with the site open. */
function plannedBy(User $planner, Site $site, WorkspaceKindEnum $kind = WorkspaceKindEnum::SinglePageDraft): Workspace
{
    $workspace = Workspace::factory()->approved()->createOne(['name' => 'Spring', 'kind' => $kind]);
    Page::withoutEvents(static fn (): Page => Page::factory()->site($site)->createOne(['workspace_id' => $workspace->id]));

    PermissionTeamContext::run($site->id, static function () use ($planner, $workspace): void {
        expect(Gate::forUser($planner)->allows('publish', $workspace))->toBeTrue();
        new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $planner);
    }, $planner);

    return $workspace->refresh();
}

function schedulerRunsLater(): void
{
    travelTo(now()->addHours(2));
    RunDueSchedulerEventsAction::run();
}

it('puts live what somebody planned who works on one site', function (WorkspaceKindEnum $kind, string $role): void {
    $workspace = plannedBy(plannerOn($this->site, $role), $this->site, $kind);

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(PermissionTeamContext::activeTeamId())->toBeNull();
})->with([
    'an Editor, a page' => [WorkspaceKindEnum::SinglePageDraft, 'planner-editor'],
    'who publishes workspaces, a workspace' => [WorkspaceKindEnum::Release, 'planner-releases'],
]);

it('puts live what somebody planned who works on every site, whichever one is open', function (bool $siteOpen): void {
    Role::findOrCreate('super_admin', 'web')->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);
    $owner = User::factory()->createOne();
    $owner->assignGlobalRole('super_admin');
    $workspace = Workspace::factory()->approved()->createOne();
    Page::withoutEvents(function () use ($workspace): void {
        Page::factory()->site($this->site)->createOne(['workspace_id' => $workspace->id]);
        Page::factory()->site($this->elsewhere)->createOne(['workspace_id' => $workspace->id]);
    });
    new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $owner);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($siteOpen ? $this->elsewhere->id : null);

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
})->with(['no site open' => false, 'a site open' => true]);

it("puts live what somebody planned with a role on every site of an application's own panel, with pages on two", function (): void {
    config(['capell.install.mode' => 'embedded']);
    $planner = User::factory()->createOne();
    resolve(UserAccess::class)->assignGlobally($planner, 'administrator');
    $workspace = Workspace::factory()->approved()->createOne();
    Page::withoutEvents(function () use ($workspace): void {
        Page::factory()->site($this->site)->createOne(['workspace_id' => $workspace->id]);
        Page::factory()->site($this->elsewhere)->createOne(['workspace_id' => $workspace->id]);
    });
    expect(Gate::forUser($planner)->allows('publish', $workspace))->toBeTrue();
    new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $planner);

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
});

it('puts live what was planned on the only site', function (bool $perSite): void {
    rolesCountPerSite($perSite);
    $this->elsewhere->forceDelete();
    $workspace = plannedBy(plannerOn($this->site), $this->site);

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
})->with(['roles for each site' => true, 'roles for the whole install' => false]);

it('opens the site of each thing in turn, and then the one that was open, also after an error', function (): void {
    $broken = plannedBy(plannerOn($this->site), $this->site);
    $next = plannedBy(plannerOn($this->elsewhere), $this->elsewhere);
    $last = plannedBy(plannerOn($this->site), $this->site);
    Event::listen('eloquent.saving: ' . Workspace::class, static function (Workspace $workspace) use ($broken): void {
        throw_if($workspace->is($broken), RuntimeException::class, 'The database is away.');
    });
    $open = Site::factory()->create();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($open->id);

    schedulerRunsLater();

    expect($broken->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($next->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and($last->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(PermissionTeamContext::activeTeamId())->toBe($open->id);
});

it('stops when the role on that site was taken away, whatever they hold elsewhere, and tells them', function (bool $siteOpen): void {
    $planner = plannerOn($this->site, 'planner-releases');
    $workspace = plannedBy($planner, $this->site, WorkspaceKindEnum::Release);
    $planner->removeRoleForSite($this->site, 'planner-releases');
    $planner->assignRoleForSite($this->elsewhere, 'planner-releases');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($siteOpen ? $this->elsewhere->id : null);

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($workspace->didNotGoLive())->toBeTrue();
    Notification::assertSentToTimes($planner, ScheduledEventFailedNotification::class, 1);
})->with(['no site open' => false, 'the other site open' => true]);

it('stops when the right was taken out of the role while the queue worker was running', function (): void {
    $workspace = plannedBy(plannerOn($this->site, 'planner-releases'), $this->site, WorkspaceKindEnum::Release);
    // Written by another process: the stored list is renewed, and what this one holds in memory is not.
    DB::table(config()->string('permission.table_names.role_has_permissions'))->delete();
    resolve(PermissionRegistrar::class)->getCacheRepository()->forget(config()->string('permission.cache.key'));

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
});

it('stops when the account was switched off, however the database says so', function (bool|int|string $switchedOff): void {
    $workspace = plannedBy(plannerOn($this->site), $this->site);
    Event::listen('eloquent.retrieved: ' . User::class, static function (User $person) use ($switchedOff): void {
        $person->setRawAttributes([...$person->getAttributes(), 'is_active' => $switchedOff], true);
    });

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
})->with(['PostgreSQL' => false, 'MySQL and SQLite' => 0, 'as text' => '0']);

it('stops when a page of another site came into the workspace, where they hold nothing', function (): void {
    $workspace = plannedBy(plannerOn($this->site, 'planner-releases'), $this->site, WorkspaceKindEnum::Release);
    Page::withoutEvents(fn (): Page => Page::factory()->site($this->elsewhere)->createOne(['workspace_id' => $workspace->id]));

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
});

it('asks about a workspace without a page where its records are, and about one for every site where they may publish', function (bool $isOfTheSite, bool $keepsRole, bool $isOtherSiteDeleted, bool $goesLive): void {
    $planner = plannerOn($this->site, 'planner-releases');
    $planner->assignRoleForSite($this->elsewhere, 'planner-releases');
    $workspace = Workspace::factory()->approved()->createOne();
    $workspace->forceFill(['created_by' => $planner->id])->saveQuietly();
    Layout::factory()->createOne(['site_id' => $isOfTheSite ? $this->site->id : null, 'workspace_id' => $workspace->id]);
    PermissionTeamContext::run($this->site->id, static fn (): Workspace => new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $planner), $planner);

    if (! $keepsRole) {
        $planner->removeRoleForSite($this->site, 'planner-releases');
    }

    if ($isOtherSiteDeleted) {
        $this->elsewhere->delete();
    }

    schedulerRunsLater();

    expect($workspace->refresh()->status)->toBe($goesLive ? WorkspaceStatusEnum::Published : WorkspaceStatusEnum::Scheduled);
})->with([
    'of the site, where they keep the role' => [true, true, false, true],
    'of the site, where they lost it' => [true, false, false, false],
    'for every site, with a role on another one left' => [false, false, false, true],
    'for every site, with a role left on a deleted one only' => [false, false, true, false],
]);

it('takes a page off the site when that was planned', function (): void {
    $planner = plannerOn($this->site);
    $workspace = plannedBy($planner, $this->site);
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $planner);
    $page = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole();

    schedulerRunsLater();
    expect($page->refresh()->visible_until)->toBeNull();
    schedulerRunsLater();

    expect($page->refresh()->visible_until?->isPast())->toBeTrue();
});
