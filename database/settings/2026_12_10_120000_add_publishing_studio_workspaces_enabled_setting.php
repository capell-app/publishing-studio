<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Support\FirstInstall;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Workspaces and approvals start off on a new install. A site upgrading from a
 * version where they were always on keeps them on when it has used them: any
 * workspace, any page waiting in review, anyone given a review role or a
 * review permission, or anyone whose page edits needed review.
 */
return new class extends SettingsMigration
{
    use ResolvesShieldPermission;

    /** Permissions that make someone part of the review flow. */
    private const array REVIEW_PERMISSIONS = [
        'submit_workspace_for_approval',
        'approve_workspace',
        'publish_workspace',
        'View:PageReviewQueuePage',
    ];

    /** A contributor's page edits go to review, so assigning the role is using reviews. */
    private const string CONTRIBUTOR_ROLE = 'page_contributor';

    public function up(): void
    {
        if ($this->migrator->exists('publishing_studio.workspaces_enabled')) {
            return;
        }

        $this->migrator->add('publishing_studio.workspaces_enabled', $this->siteHasUsedWorkspaces());
    }

    private function siteHasUsedWorkspaces(): bool
    {
        return $this->hasWorkspaces() || $this->hasPagesInReview() || $this->hasAssignedReviewRole() || $this->hasDirectReviewPermission();
    }

    private function hasWorkspaces(): bool
    {
        $table = TableName::resolve('workspaces');

        return Schema::hasTable($table) && DB::table($table)->exists();
    }

    private function hasPagesInReview(): bool
    {
        $table = TableName::resolve('page_workflow_states');

        return Schema::hasTable($table)
            && DB::table($table)->whereIn('status', ['in_review', 'changes_requested'])->exists();
    }

    /**
     * A role counts when someone holds it and it either grants a review
     * permission, is the page contributor role, or can update pages without
     * publishing them (that person's page edits went to review). The last says
     * nothing on a first install, where Core's own Author role is one. The package
     * installer creates its review roles on every site, so a role only counts
     * once someone holds it. The super admin holds every permission on every
     * site and never counts.
     */
    private function hasAssignedReviewRole(): bool
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');

        if (! is_array($tables) || ! is_array($columns)) {
            return false;
        }

        $roles = $tables['roles'] ?? null;
        $permissions = $tables['permissions'] ?? null;
        $roleHasPermissions = $tables['role_has_permissions'] ?? null;
        $modelHasRoles = $tables['model_has_roles'] ?? null;

        if (! is_string($roles) || ! is_string($permissions) || ! is_string($roleHasPermissions) || ! is_string($modelHasRoles)) {
            return false;
        }

        foreach ([$roles, $permissions, $roleHasPermissions, $modelHasRoles] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        $roleKey = is_string($columns['role_pivot_key'] ?? null) ? $columns['role_pivot_key'] : 'role_id';
        $permissionKey = is_string($columns['permission_pivot_key'] ?? null) ? $columns['permission_pivot_key'] : 'permission_id';
        $superAdmin = config('filament-shield.super_admin.name', 'super_admin');
        /** @param list<string> $names */
        $grants = function (array $names) use ($roles, $permissions, $roleHasPermissions, $roleKey, $permissionKey): Closure {
            return function (Builder $granted) use ($names, $roles, $permissions, $roleHasPermissions, $roleKey, $permissionKey): void {
                $granted->from($roleHasPermissions)
                    ->join($permissions, $permissions . '.id', '=', $roleHasPermissions . '.' . $permissionKey)
                    ->whereColumn($roleHasPermissions . '.' . $roleKey, $roles . '.id')
                    ->whereIn($permissions . '.name', $names);
            };
        };

        return DB::table($roles)
            ->where($roles . '.name', '!=', is_string($superAdmin) ? $superAdmin : 'super_admin')
            ->where(function (Builder $query) use ($roles, $grants): void {
                $query->where($roles . '.name', self::CONTRIBUTOR_ROLE)
                    ->orWhereExists($grants(self::REVIEW_PERMISSIONS))
                    ->when(! FirstInstall::isRunning(), static fn (Builder $roleQuery): Builder => $roleQuery->orWhere(function (Builder $editsNeedReview) use ($grants): void {
                        $editsNeedReview->whereExists($grants([self::permission('update', 'Page')]))
                            ->whereNotExists($grants([CapellPermission::PublishPage->name()]));
                    }));
            })
            ->whereExists(function (Builder $assigned) use ($roles, $modelHasRoles, $roleKey): void {
                $assigned->from($modelHasRoles)->whereColumn($modelHasRoles . '.' . $roleKey, $roles . '.id');
            })
            ->exists();
    }

    /** A review permission given to someone directly, not through a role. */
    private function hasDirectReviewPermission(): bool
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $permissions = is_array($tables) ? ($tables['permissions'] ?? null) : null;
        $modelHasPermissions = is_array($tables) ? ($tables['model_has_permissions'] ?? null) : null;

        if (! is_string($permissions) || ! is_string($modelHasPermissions) || ! Schema::hasTable($permissions) || ! Schema::hasTable($modelHasPermissions)) {
            return false;
        }

        $permissionKey = is_array($columns) && is_string($columns['permission_pivot_key'] ?? null) ? $columns['permission_pivot_key'] : 'permission_id';

        return DB::table($modelHasPermissions)
            ->join($permissions, $permissions . '.id', '=', $modelHasPermissions . '.' . $permissionKey)
            ->whereIn($permissions . '.name', self::REVIEW_PERMISSIONS)
            ->exists();
    }
};
