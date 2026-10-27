<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Policies\PreviewLinkPolicy;
use Capell\PublishingStudio\Policies\WorkspacePolicy;
use Capell\Tests\Fixtures\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;

function previewLinkWorkspacePermission(string $ability): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $ability,
        separator: $permissions->separator,
        subject: 'Workspace',
        case: $permissions->case,
    );
}

it('resolves the preview link policy and denies strict resource navigation without workspace permissions', function (): void {
    $user = User::factory()->create();
    auth()->setUser($user);
    Filament::setCurrentPanel(Panel::make()->id('admin')->authGuard('web')->strictAuthorization());

    expect(Gate::getPolicyFor(PreviewLink::class))->toBeInstanceOf(PreviewLinkPolicy::class)
        ->and(PreviewLinkResource::getAuthorizationResponse('viewAny')->denied())->toBeTrue();
});

it('uses existing seeded workspace permissions for strict preview link navigation', function (string $ability): void {
    AssignPermissionsToRole::run(resources: [WorkspaceResource::class]);
    $permission = previewLinkWorkspacePermission($ability);
    expect(Permission::query()->where('name', $permission)->exists())->toBeTrue();

    $user = User::factory()->create();
    $user->givePermissionTo($permission);
    auth()->setUser($user);
    Filament::setCurrentPanel(Panel::make()->id('admin')->authGuard('web')->strictAuthorization());

    expect(PreviewLinkResource::getAuthorizationResponse('viewAny')->allowed())->toBeTrue();
})->with([
    'view_any',
    'view',
]);

it('checks both the workspace permission and workspace ownership for preview link records', function (): void {
    $permission = previewLinkWorkspacePermission('view');
    Permission::findOrCreate($permission);
    $creator = User::factory()->create();
    $other = User::factory()->create();
    $other->givePermissionTo($permission);
    $this->actingAs($creator);
    $workspace = Workspace::factory()->create();
    $link = new PreviewLink;
    $link->setRelation('workspace', $workspace);
    $policy = resolve(PreviewLinkPolicy::class);

    expect($policy->view($creator, $link))->toBeFalse()
        ->and($policy->view($other, $link))->toBeFalse()
        ->and($policy->update($other, $link))->toBeFalse();

    $creator->givePermissionTo($permission);

    expect($policy->view($creator, $link))->toBeTrue()
        ->and($policy->update($creator, $link))->toBeTrue()
        ->and($policy->create($creator))->toBeFalse()
        ->and($policy->delete($creator, $link))->toBeFalse()
        ->and($policy->deleteAny($creator))->toBeFalse();

    $link->setRelation('workspace', null);
    expect($policy->view($creator, $link))->toBeFalse();
});

it('keeps super admin preview link decisions consistent with WorkspacePolicy', function (): void {
    AssignPermissionsToRole::run(resources: [WorkspaceResource::class]);
    SeedDefaultRolesAction::run();
    $user = User::factory()->create();
    $user->assignRole('super_admin');
    $workspace = Workspace::factory()->create();
    $link = new PreviewLink;
    $link->setRelation('workspace', $workspace);
    $policy = resolve(PreviewLinkPolicy::class);
    $workspaces = resolve(WorkspacePolicy::class);

    expect($policy->viewAny($user))->toBeTrue()
        ->and($policy->viewAny($user))->toBe($workspaces->viewAny($user))
        ->and($policy->view($user, $link))->toBe($workspaces->preview($user, $workspace));
});
