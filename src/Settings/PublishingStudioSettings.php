<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Settings;

use Capell\Core\Contracts\SettingsContract;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Spatie\LaravelSettings\Settings;
use Throwable;

final class PublishingStudioSettings extends Settings implements SettingsContract
{
    /** On unless stored off: a new install stores it off, and a missing value keeps the review gate. */
    public bool $workspaces_enabled = true;

    public static function group(): string
    {
        return 'publishing_studio';
    }

    public static function schema(): string
    {
        return PublishingStudioSettingsSchema::class;
    }

    /**
     * Whether workspaces and approvals are on. While the setting cannot be read (its migration has not
     * run yet) they count as on, so a contributor's edits keep going to review rather than straight live.
     */
    public static function workspacesEnabled(): bool
    {
        try {
            return resolve(self::class)->workspaces_enabled;
        } catch (Throwable) {
            return true;
        }
    }
}
