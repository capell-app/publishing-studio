<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

/** Someone who may create and copy pages but not publish them. A copy can only go onto a site they work on. */
function signInWorkspacePageCreator(Site $site): void
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $shield = Utils::getConfig()->permissions;
    $permissions = collect(['view_any', 'view', 'create', 'update', 'replicate'])
        ->map(fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $shield->separator, subject: 'Page', case: $shield->case))
        ->all();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('workspace-page-creator');
    $role->syncPermissions($permissions);

    /** @var User $user */
    $user = test()->createUserWithPermission($permissions);
    $user->assignRoleForSite($site, $role->name);

    test()->actingAs($user);
}

it('lets a creator who cannot publish make and copy live-dated pages inside a workspace, staged until it is published', function (): void {
    $live = Page::factory()->create(['visible_from' => now()->subDay()]);
    $site = $live->site;
    $workspace = Workspace::factory()->create();
    signInWorkspacePageCreator(Site::query()->whereKey($live->site_id)->sole());

    // Outside a workspace the same new live page needs review, so it is refused.
    expect(fn (): Page => Page::factory()->site($site)->create(['name' => 'Straight to live', 'visible_from' => now()->subMinute()]))
        ->toThrow(AuthorizationException::class);

    [$created, $copy] = WorkspaceContext::runWith($workspace, fn (): array => [
        Page::factory()->site($site)->create(['name' => 'Workspace page', 'visible_from' => now()->subMinute()]),
        ReplicatePageAction::run($live, ['name' => 'Workspace copy']),
    ]);

    foreach ([$created, $copy] as $page) {
        expect($page->getAttributes()['workspace_id'])->toBe($workspace->getKey())
            ->and($page->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::draft);
    }
});
