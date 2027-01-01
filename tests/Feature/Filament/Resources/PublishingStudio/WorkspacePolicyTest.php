<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Policies\WorkspacePolicy;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Build a Shield-formatted permission name using the same config-driven logic
 * as the policy itself, so these tests stay correct under any Shield config.
 */
function workspacePermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'Workspace',
        case: $permissions->case,
    );
}

/**
 * Give $user a site-scoped role on $site so getAssignedSiteIds() reports it,
 * and point the permission registrar at that team for the rest of the test.
 */
function assignWorkspaceSiteRole(User $user, Site $site): void
{
    $role = Role::findOrCreate('publishing-studio-site-editor', 'web');

    $user->assignRole($role);

    DB::table('model_has_roles')
        ->where('role_id', $role->getKey())
        ->where('model_type', $user->getMorphClass())
        ->where('model_id', $user->getKey())
        ->update(['team_id' => $site->getKey()]);

    $siteId = $site->getKey();

    if (! is_int($siteId) && ! is_string($siteId)) {
        throw new LogicException('Expected the test site key to be an integer or string.');
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($siteId);

    $user->unsetRelation('roles');
}

beforeEach(function (): void {
    Permission::findOrCreate(workspacePermission('view_any'));
    Permission::findOrCreate(workspacePermission('view'));
    Permission::findOrCreate(workspacePermission('create'));
    Permission::findOrCreate(workspacePermission('update'));
    Permission::findOrCreate(workspacePermission('delete'));
    Permission::findOrCreate(InstallWorkspaceRolesAction::PERMISSION_SUBMIT);
    Permission::findOrCreate(InstallWorkspaceRolesAction::PERMISSION_APPROVE);
    Permission::findOrCreate(InstallWorkspaceRolesAction::PERMISSION_PUBLISH);
    SeedDefaultRolesAction::run();
});

// --- viewAny ---

it('super_admin can view any workspace', function (): void {
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    $policy = new WorkspacePolicy;

    expect($policy->viewAny($user))->toBeTrue();
});

it('user with view_any permission can view any workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('view_any'));

    $policy = new WorkspacePolicy;

    expect($policy->viewAny($user))->toBeTrue();
});

it('user with only view permission passes viewAny via fallback', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('view'));

    $policy = new WorkspacePolicy;

    // viewAny falls back to view permission so editors can reach the list.
    expect($policy->viewAny($user))->toBeTrue();
});

it('user without workspace permissions cannot view any workspace', function (): void {
    $user = User::factory()->create();

    $policy = new WorkspacePolicy;

    expect($policy->viewAny($user))->toBeFalse();
});

// --- create ---

it('denies unscoped bulk and unsupported workspace operations even with CRUD permissions', function (string $ability, bool $recordAbility): void {
    $user = User::factory()->create();
    $user->givePermissionTo([
        workspacePermission('view'),
        workspacePermission('create'),
        workspacePermission('update'),
        workspacePermission('delete'),
    ]);
    test()->actingAs($user);
    $workspace = Workspace::factory()->create();
    $policy = new WorkspacePolicy;

    expect($policy->delete($user, $workspace))->toBeTrue()
        ->and($recordAbility ? $policy->{$ability}($user, $workspace) : $policy->{$ability}($user))->toBeFalse();
})->with([
    'bulk delete' => ['deleteAny', false],
    'bulk restore' => ['restoreAny', false],
    'force delete' => ['forceDelete', true],
    'bulk force delete' => ['forceDeleteAny', false],
    'replicate' => ['replicate', true],
    'reorder' => ['reorder', false],
]);

it('lets whoever may delete a workspace restore it for 30 days', function (int $daysAgo, bool $mayRestore): void {
    [$deleter, $reader, $elsewhere] = User::factory()->count(3)->create();
    [$site, $otherSite] = Site::factory()->count(2)->create();
    $deleter->givePermissionTo(workspacePermission('delete'));
    $elsewhere->givePermissionTo(workspacePermission('delete'));
    $reader->givePermissionTo(workspacePermission('view'));
    assignWorkspaceSiteRole($elsewhere, $otherSite);
    assignWorkspaceSiteRole($reader, $site);
    assignWorkspaceSiteRole($deleter, $site);
    $workspace = Workspace::factory()->create();
    Page::factory()->site($site)->createOne(['workspace_id' => $workspace->getKey()]);
    $policy = new WorkspacePolicy;

    expect($policy->restore($deleter, $workspace))->toBeFalse();

    $workspace->delete();
    $this->travel($daysAgo)->days();

    expect($policy->restore($deleter, $workspace))->toBe($mayRestore)
        ->and($policy->restore($reader, $workspace))->toBeFalse()
        ->and($policy->restore($elsewhere, $workspace))->toBeFalse();
})->with(['the same day' => [0, true], 'on the last day' => [29, true], 'after it' => [31, false]]);

it('user with create permission can create a workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('create'));

    $policy = new WorkspacePolicy;

    expect($policy->create($user))->toBeTrue();
});

// --- update ---

it('user with update permission can update an editable workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('update'));

    // actorCanUseWorkspace only allows a page-less workspace for its own
    // creator, so authenticate as $user before it is created and let the
    // userstamps hook stamp created_by automatically.
    test()->actingAs($user);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);

    $policy = new WorkspacePolicy;

    expect($policy->update($user, $workspace))->toBeTrue();
});

it('user with update permission cannot update a non-editable workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('update'));

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);

    $policy = new WorkspacePolicy;

    expect($policy->update($user, $workspace))->toBeFalse();
});

it('user with update permission cannot update a page-less workspace they did not create', function (): void {
    // Regression: actorCanUseWorkspace previously fail-opened for ANY
    // non-global actor whenever a workspace had no linked pages yet
    // (nothing to derive a site from). It must now deny anyone but the
    // workspace's own creator, even when the actor otherwise holds the
    // update permission.
    $creator = User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(workspacePermission('update'));

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);

    $policy = new WorkspacePolicy;

    expect($workspace->created_by)->toBe($creator->getKey())
        ->and($policy->update($user, $workspace))->toBeFalse();
});

// --- approve ---

it('user with approve permission can approve a workspace in review', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_APPROVE);

    // See the update-permission test above for why actingAs precedes create().
    test()->actingAs($user);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);

    $policy = new WorkspacePolicy;

    expect($policy->approve($user, $workspace))->toBeTrue();
});

it('user with approve permission cannot approve a workspace not in review', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_APPROVE);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);

    $policy = new WorkspacePolicy;

    expect($policy->approve($user, $workspace))->toBeFalse();
});

// --- publish ---

it('user with publish permission can publish an approved workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_PUBLISH);

    // See the update-permission test above for why actingAs precedes create().
    test()->actingAs($user);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Approved]);

    $policy = new WorkspacePolicy;

    expect($policy->publish($user, $workspace))->toBeTrue();
});

it('user with publish permission can manage a scheduled workspace publish', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_PUBLISH);

    // See the update-permission test above for why actingAs precedes create().
    test()->actingAs($user);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Scheduled]);

    $policy = new WorkspacePolicy;

    expect($policy->publish($user, $workspace))->toBeTrue();
});

// --- non-creator with permission on an assigned site ---
//
// The creator-only rule applies ONLY to page-less workspaces. Once a workspace
// has a page on a site the actor is assigned to, permission alone must still be
// enough — these pin down that the fail-open fix did not make creator-ship a
// requirement for approve/publish/update.

it('non-creator with approve permission can approve a workspace holding a page on their assigned site', function (): void {
    $site = Site::factory()->create();
    $creator = User::factory()->create();
    $user = User::factory()->create();

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    Page::factory()->site($site)->create(['workspace_id' => $workspace->getKey()]);

    assignWorkspaceSiteRole($user, $site);
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_APPROVE);
    test()->actingAs($user);

    $policy = new WorkspacePolicy;

    expect($workspace->created_by)->toBe($creator->getKey())
        ->and($user->getAssignedSiteIds()->all())->toContain($site->getKey())
        ->and($policy->approve($user, $workspace))->toBeTrue();
});

it('non-creator with publish permission can publish an approved workspace holding a page on their assigned site', function (): void {
    $site = Site::factory()->create();
    $creator = User::factory()->create();
    $user = User::factory()->create();

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Approved]);
    Page::factory()->site($site)->create(['workspace_id' => $workspace->getKey()]);

    assignWorkspaceSiteRole($user, $site);
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_PUBLISH);
    test()->actingAs($user);

    $policy = new WorkspacePolicy;

    expect($workspace->created_by)->toBe($creator->getKey())
        ->and($policy->publish($user, $workspace))->toBeTrue();
});

it('non-creator with update permission can update an open workspace holding a page on their assigned site', function (): void {
    $site = Site::factory()->create();
    $creator = User::factory()->create();
    $user = User::factory()->create();

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);
    Page::factory()->site($site)->create(['workspace_id' => $workspace->getKey()]);

    assignWorkspaceSiteRole($user, $site);
    $user->givePermissionTo(workspacePermission('update'));
    test()->actingAs($user);

    $policy = new WorkspacePolicy;

    expect($workspace->created_by)->toBe($creator->getKey())
        ->and($policy->update($user, $workspace))->toBeTrue();
});

it('user with publish permission cannot publish an open workspace', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo(InstallWorkspaceRolesAction::PERMISSION_PUBLISH);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);

    $policy = new WorkspacePolicy;

    expect($policy->publish($user, $workspace))->toBeFalse();
});
