<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class WorkspaceSchema
{
    /** @var array<string, bool> */
    private static array $tableExists = [];

    /** @var array<string, bool> */
    private static array $columnExists = [];

    public static function isReady(): bool
    {
        try {
            return self::hasWorkspaceTable()
                && self::hasTable((new Version)->getTable())
                && self::hasColumn((new Page)->getTable(), 'workspace_id');
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether the admin shows workspaces anywhere: they are switched on, and their tables are there. */
    public static function isShown(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && self::isReady();
    }

    /** Whether somebody with the right may open workspaces: also while they are switched off, as long as one is unfinished. */
    public static function isWithinReach(): bool
    {
        return self::isReady() && (PublishingStudioSettings::workspacesEnabled()
            || Workspace::query()->whereNotIn('status', [WorkspaceStatusEnum::Published->value, WorkspaceStatusEnum::Abandoned->value])->exists());
    }

    public static function hasWorkspaceTable(): bool
    {
        return self::hasTable((new Workspace)->getTable());
    }

    public static function hasTable(string $table): bool
    {
        try {
            if (self::$tableExists[$table] ?? false) {
                return true;
            }

            $exists = Schema::hasTable($table);

            if ($exists) {
                self::$tableExists[$table] = true;
            }

            return $exists;
        } catch (Throwable) {
            return false;
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $cacheKey = $table . ':' . $column;

        try {
            if (self::$columnExists[$cacheKey] ?? false) {
                return true;
            }

            $exists = Schema::hasColumn($table, $column);

            if ($exists) {
                self::$columnExists[$cacheKey] = true;
            }

            return $exists;
        } catch (Throwable) {
            return false;
        }
    }
}
