<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Review;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Enums\Install\InstallMode;
use Capell\PublishingStudio\Actions\EnsurePublishingStudioPermissionsAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Installs the two page review roles. Each permission is one that code enforces:
 * the Page policy checks view and update, Core's approve and request-changes
 * actions check publish, and the review queue page checks its own page permission.
 *
 *   - page_contributor: opens and edits pages and submits them for review. No publish.
 *   - page_reviewer: the same, plus approve, request changes and the review queue.
 *
 * Re-running is safe: roles and permissions are looked up before they are created
 * and attachments are additive. Names follow the host's Shield configuration.
 */
final class InstallPageReviewRolesAction
{
    use AsFake;
    use AsObject;
    use ResolvesShieldPermission;

    public const string ROLE_CONTRIBUTOR = 'page_contributor';

    public const string ROLE_REVIEWER = 'page_reviewer';

    private const string SUBJECT = 'Page';

    public function handle(?string $guardName = null): void
    {
        // Inside an application's own panel the role tables are the application's, and Capell never writes to them.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $guard = $guardName ?? config()->string('auth.defaults.guard', 'web');

        EnsurePublishingStudioPermissionsAction::run($guard);

        $contributorPermissions = array_map(
            fn (string $affix): Permission => $this->ensurePermission($affix, $guard),
            ['view_any', 'view', 'update'],
        );

        $reviewerPermissions = [
            ...$contributorPermissions,
            $this->ensurePermission('publish', $guard),
            Permission::query()
                ->where('name', PublishingStudioPermission::ViewPageReviewQueuePage->value)
                ->where('guard_name', $guard)
                ->firstOrFail(),
        ];

        $this->role(self::ROLE_CONTRIBUTOR, $guard)->givePermissionTo($contributorPermissions);
        $this->role(self::ROLE_REVIEWER, $guard)->givePermissionTo($reviewerPermissions);

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function ensurePermission(string $affix, string $guardName): Permission
    {
        /** @var Permission $permission */
        $permission = Permission::query()->firstOrCreate([
            'name' => self::permission($affix, self::SUBJECT),
            'guard_name' => $guardName,
        ]);

        return $permission;
    }

    private function role(string $name, string $guardName): Role
    {
        /** @var Role $role */
        $role = Role::query()->firstOrCreate(['name' => $name, 'guard_name' => $guardName]);

        return $role;
    }
}
