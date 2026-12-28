<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Support\TableName;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the package is being installed for the first time by the migrations that run now.
 *
 * Its very first settings migration runs once in the life of a site, so a site that updates never starts it again. Seeing it
 * start is the only thing that counts as a first install: whatever cannot be told is a site that keeps what it uses.
 */
final class FirstInstall
{
    private const string FIRST_SETTINGS = '2026_05_10_190867_01_add_publishing_studio_settings';

    private static bool $isRunning = false;

    public static function isRunning(): bool
    {
        return self::$isRunning;
    }

    public static function watch(): void
    {
        self::$isRunning = false;

        Event::listen(MigrationStarted::class, static function (MigrationStarted $event): void {
            if ($event->method === 'up' && $event->name === self::FIRST_SETTINGS) {
                self::$isRunning = ! self::wasHereBefore();
            }
        });
        Event::listen(MigrationsEnded::class, static function (): void {
            self::$isRunning = false;
        });
    }

    /** A site whose list of migrations was lost starts them all again, but still has its settings or a workspace. */
    private static function wasHereBefore(): bool
    {
        $settings = config('settings.repositories.database.table') ?? 'settings';
        $workspaces = TableName::resolve('workspaces');

        return (is_string($settings) && Schema::hasTable($settings) && DB::table($settings)->where('group', 'publishing_studio')->exists())
            || (Schema::hasTable($workspaces) && DB::table($workspaces)->exists());
    }
}
