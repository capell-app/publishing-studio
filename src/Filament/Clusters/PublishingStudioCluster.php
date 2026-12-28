<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Clusters;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Override;

/**
 * Groups the package's screens behind one sidebar item; its screens appear as
 * the cluster's sub-navigation.
 */
final class PublishingStudioCluster extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?string $slug = 'publishing-studio';

    // Core silences the inherited flag on every contributed page; a cluster is the sidebar entry, so it keeps its own.
    protected static bool $shouldRegisterNavigation = true;

    /**
     * A cluster has no screen of its own: let in only someone who can open one of its screens, so others get a 403
     * rather than an empty page. Nothing names it while workspaces are off.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && self::canAccessClusteredComponents();
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && parent::shouldRegisterNavigation();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-publishing-studio::cluster.label');
    }

    #[Override]
    public static function getClusterBreadcrumb(): string
    {
        return (string) __('capell-publishing-studio::cluster.label');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Website;
    }

    /** @return array{section: string, about: string} how Capell's Settings screen lists this screen */
    public static function settingsScreen(): array
    {
        return ['section' => 'content', 'about' => (string) __('capell-publishing-studio::cluster.settings_screen_about')];
    }
}
