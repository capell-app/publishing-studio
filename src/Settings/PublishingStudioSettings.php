<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Settings;

use Capell\Core\Contracts\SettingsContract;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Spatie\LaravelSettings\Settings;
use Throwable;

final class PublishingStudioSettings extends Settings implements SettingsContract
{
    /** On unless stored off: a new install stores it off, and a missing value keeps workspaces within reach. */
    public bool $workspaces_enabled = true;

    /** @var array<int|string, bool>|null whether changes need approval, by site; a site without an entry has it off, null is not stored yet */
    public ?array $approvals = null;

    public static function group(): string
    {
        return 'publishing_studio';
    }

    public static function schema(): string
    {
        return PublishingStudioSettingsSchema::class;
    }

    /** While the setting cannot be read (its migration has not run yet) workspaces count as on, so nobody loses sight of one. */
    public static function workspacesEnabled(): bool
    {
        try {
            return resolve(self::class)->workspaces_enabled;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Whether changes to the pages and articles of this site need approval. Without it nobody gains a right: who may not
     * publish saves a draft. Until its row is stored it works as before the update, when one switch was for both.
     */
    public static function approvalsOn(int $siteId): bool
    {
        $stored = self::storedApprovals();

        return $stored === null ? self::workspacesEnabled() : (bool) ($stored[$siteId] ?? false);
    }

    /** @return list<int> */
    public static function sitesWithApprovals(): array
    {
        $stored = self::storedApprovals();

        return match (true) {
            $stored !== null => array_map(intval(...), array_keys(array_filter($stored))),
            self::workspacesEnabled() => array_values(Site::query()->get(['id'])->map(static fn (Site $site): int => $site->id)->all()),
            default => [],
        };
    }

    /** @return array<int|string, bool>|null null while the migration has not stored it */
    private static function storedApprovals(): ?array
    {
        try {
            return resolve(self::class)->approvals;
        } catch (Throwable) {
            return null;
        }
    }
}
