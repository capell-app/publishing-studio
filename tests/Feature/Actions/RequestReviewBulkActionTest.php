<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\RequestReviewBulkAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/**
 * Give $user a site-scoped role on $site so getAssignedSiteIds() reports it.
 */
function requestReviewAssignSiteRole(User $user, Site $site): void
{
    $role = Role::findOrCreate('publishing-studio-bulk-site-editor', 'web');

    $user->assignRole($role);

    DB::table('model_has_roles')
        ->where('role_id', $role->getKey())
        ->where('model_type', $user->getMorphClass())
        ->where('model_id', $user->getKey())
        ->update(['team_id' => $site->getKey()]);

    $siteId = $site->getKey();

    if (! is_int($siteId) && ! is_string($siteId)) {
        throw new LogicException('Expected the assigned site key to be scalar.');
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($siteId);

    $user->unsetRelation('roles');
}

test('flips Open publishing-studio to InReview and skips others', function (): void {
    Permission::query()->firstOrCreate(['name' => 'Update:Workspace', 'guard_name' => 'web']);

    // actorCanUseWorkspace only allows a page-less workspace for its own
    // creator, so authenticate as the actor before creating them and let the
    // userstamps hook stamp created_by automatically.
    $actor = publishingStudioTestInstance(test()->createUserWithPermission('Update:Workspace'), User::class);
    test()->actingAs($actor);

    $openWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
    ]);
    $inReviewWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::InReview->value,
    ]);
    $publishedWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Published->value,
    ]);

    $result = RequestReviewBulkAction::run(
        Collection::make([$openWorkspace, $inReviewWorkspace, $publishedWorkspace]),
        $actor,
    );

    expect($result['requested'])->toBe(1)
        ->and($result['skipped'])->toBe(2);

    $openWorkspace->refresh();
    expect($openWorkspace->status)->toBe(WorkspaceStatusEnum::InReview);
});

test('a non-creator with permission can still request review on a workspace on their assigned site', function (): void {
    Permission::query()->firstOrCreate(['name' => 'Update:Workspace', 'guard_name' => 'web']);

    $site = Site::factory()->create();
    $creator = publishingStudioTestInstance(test()->createUserWithPermission('Update:Workspace'), User::class);
    $actor = publishingStudioTestInstance(test()->createUserWithPermission('Update:Workspace'), User::class);

    test()->actingAs($creator);
    $openWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
    ]);
    Page::factory()->site($site)->create(['workspace_id' => $openWorkspace->getKey()]);

    requestReviewAssignSiteRole($actor, $site);
    test()->actingAs($actor);

    $result = RequestReviewBulkAction::run(Collection::make([$openWorkspace]), $actor);

    expect($openWorkspace->created_by)->toBe($creator->getKey())
        ->and($result['requested'])->toBe(1)
        ->and($result['skipped'])->toBe(0);

    $openWorkspace->refresh();
    expect($openWorkspace->status)->toBe(WorkspaceStatusEnum::InReview);
});
