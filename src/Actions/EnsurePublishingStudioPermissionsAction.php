<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Enums\Install\InstallMode;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class EnsurePublishingStudioPermissionsAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $guardName = null): void
    {
        // Inside an application's own panel the role tables are the application's, and Capell never writes to them.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $guard = $guardName ?? config('auth.defaults.guard', 'web');

        foreach (PublishingStudioPermission::cases() as $permission) {
            Permission::query()->firstOrCreate([
                'name' => $permission->value,
                'guard_name' => $guard,
            ]);
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
