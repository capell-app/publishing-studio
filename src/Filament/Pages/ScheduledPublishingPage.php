<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages;

use BackedEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\PublishingStudio\Actions\DashboardReports\BuildVisibleEditorialCalendarEventsAction;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\Tables\ScheduledPublishingTable;
use Capell\PublishingStudio\Filament\Widgets\ContentSchedulerCalendarFilamentWidget;
use Capell\PublishingStudio\Filament\Widgets\ContentSchedulerOverviewFilamentWidget;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Override;

class ScheduledPublishingPage extends Page implements HasActions, HasTable
{
    use HasCapellPageShield {
        canAccess as rolesAllowThisPage;
    }
    use HasNavigationBadge;
    use InteractsWithActions;
    use InteractsWithTable;

    /** @var array<string, mixed>|null */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    protected static ?string $cluster = PublishingStudioCluster::class;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'scheduled-publishing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::CalendarDays;

    protected string $view = 'capell-admin::components.pages.table';

    protected static ?int $navigationSort = 1;

    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && static::rolesAllowThisPage();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-publishing-studio::scheduler.navigation.label');
    }

    #[Override]
    public static function getNavigationBadge(): ?string
    {
        $count = BuildVisibleEditorialCalendarEventsAction::run()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return ScheduledPublishingTable::configure($table);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-publishing-studio::scheduler.subheading');
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-publishing-studio::scheduler.title');
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return [
            ContentSchedulerOverviewFilamentWidget::class,
            ContentSchedulerCalendarFilamentWidget::class,
        ];
    }
}
