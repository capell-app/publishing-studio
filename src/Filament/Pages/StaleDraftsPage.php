<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages;

use BackedEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\Tables\StaleDraftsTable;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class StaleDraftsPage extends Page implements HasActions, HasTable
{
    use HasCapellPageShield {
        canAccess as rolesAllowThisPage;
    }
    use HasNavigationBadge;
    use InteractsWithActions;
    use InteractsWithTable;

    protected static ?string $cluster = PublishingStudioCluster::class;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'stale-drafts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Clock;

    protected string $view = 'capell-admin::components.pages.table';

    protected static ?int $navigationSort = 2;

    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && static::rolesAllowThisPage();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-admin::navigation.stale_drafts'));
    }

    public static function table(Table $table): Table
    {
        return StaleDraftsTable::configure($table);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::generic.stale_drafts_info');
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::heading.stale_drafts');
    }
}
