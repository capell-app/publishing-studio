<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages;

use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\Tables\PageReviewQueueTable;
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

class PageReviewQueuePage extends Page implements HasActions, HasTable
{
    use HasPageShield {
        canAccess as shieldCanAccess;
    }
    use InteractsWithActions;
    use InteractsWithTable;

    protected static ?string $cluster = PublishingStudioCluster::class;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'page-review-queue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ClipboardDocumentCheck;

    protected string $view = 'capell-admin::components.pages.table';

    protected static ?int $navigationSort = 1;

    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && static::shieldCanAccess();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-publishing-studio::review.queue.navigation');
    }

    public static function table(Table $table): Table
    {
        return PageReviewQueueTable::configure($table);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-publishing-studio::review.queue.subheading');
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-publishing-studio::review.queue.title');
    }
}
