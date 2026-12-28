<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages;

use BackedEnum;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\PublishingStudio\Actions\Review\ListRecordsSentForReviewAction;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\Tables\PageReviewQueueTable;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Carbon\CarbonImmutable;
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
    use HasCapellPageShield {
        canAccess as rolesAllowThisPage;
    }
    use InteractsWithActions;
    use InteractsWithTable;

    protected static ?string $cluster = PublishingStudioCluster::class;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'page-review-queue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ClipboardDocumentCheck;

    protected string $view = 'capell-publishing-studio::filament.pages.page-review-queue';

    protected static ?int $navigationSort = 1;

    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && static::rolesAllowThisPage();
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

    /** Pages and articles sent for review, decided where they open. The table lists pages reviewed on a copy in a workspace. */
    #[Override]
    protected function getViewData(): array
    {
        $actor = auth()->user();

        return [
            'records' => $actor === null ? [] : array_map(
                static fn (DashboardApprovalItemData $item): array => [
                    'title' => $item->title,
                    'about' => $item->siteName . ' · ' . $item->submitter,
                    'submitted' => $item->submittedAt === null ? null : CarbonImmutable::parse($item->submittedAt)->diffForHumans(),
                    'url' => $item->reviewUrl,
                ],
                ListRecordsSentForReviewAction::run($actor),
            ),
        ];
    }
}
