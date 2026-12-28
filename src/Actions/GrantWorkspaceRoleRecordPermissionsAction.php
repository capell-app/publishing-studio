<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Enums\Install\InstallMode;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Gives the package's editor, reviewer and release manager roles the Workspace
 * record permissions they need to open and edit a workspace. Without them a
 * reviewer-only user holds approve but cannot reach the workspace to approve it.
 *
 * Permission names follow the host's Filament Shield format, so they match what
 * WorkspacePolicy checks and what `shield:generate` creates. Site access and the
 * workspace status still limit what each user can do. Roles that do not exist
 * are skipped; this never creates roles.
 */
final class GrantWorkspaceRoleRecordPermissionsAction
{
    use AsFake;
    use AsObject;
    use ResolvesShieldPermission;

    /** @var list<string> */
    public const array RECORD_PERMISSION_AFFIXES = ['view_any', 'view', 'create', 'update'];

    /** @var list<string> */
    public const array ROLES = [
        InstallWorkspaceRolesAction::ROLE_EDITOR,
        InstallWorkspaceRolesAction::ROLE_REVIEWER,
        InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER,
    ];

    private const string SUBJECT = 'Workspace';

    public function handle(?string $guardName = null): void
    {
        // Inside an application's own panel the role tables are the application's, and Capell never writes to them.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $guard = $guardName ?? config()->string('auth.defaults.guard', 'web');

        $permissions = array_map(
            fn (string $affix): Permission => $this->recordPermission($affix, $guard),
            self::RECORD_PERMISSION_AFFIXES,
        );

        Role::query()
            ->where('guard_name', $guard)
            ->whereIn('name', self::ROLES)
            ->with('permissions')
            ->get()
            ->each(function (Role $role) use ($permissions): void {
                $role->givePermissionTo($permissions);
            });

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function recordPermission(string $affix, string $guardName): Permission
    {
        /** @var Permission $permission */
        $permission = Permission::query()->firstOrCreate([
            'name' => self::permission($affix, self::SUBJECT),
            'guard_name' => $guardName,
        ]);

        return $permission;
    }
}
