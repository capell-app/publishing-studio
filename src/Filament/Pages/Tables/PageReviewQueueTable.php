<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages\Tables;

use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Review\BuildPageReviewQueueQueryAction;
use Capell\PublishingStudio\Filament\Actions\Review\ApprovePageReviewAction;
use Capell\PublishingStudio\Filament\Actions\Review\RequestPageReviewChangesAction;
use Capell\PublishingStudio\Support\Review\StagedPageReview;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

class PageReviewQueueTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return $table
            ->query(fn () => BuildPageReviewQueueQueryAction::run(auth()->user()))
            ->emptyStateHeading(__('capell-publishing-studio::review.queue.empty'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('capell-admin::table.name'))
                    ->size('sm')
                    ->searchable(),
                DateColumn::make('review_submitted_at')
                    ->label(__('capell-publishing-studio::review.queue.submitted_at'))
                    ->size('sm'),
            ])
            ->recordActions([
                ApprovePageReviewAction::make(),
                RequestPageReviewChangesAction::make(),
            ])
            // A page whose changes were staged for review opens on the staged copy,
            // so the reviewer sees the changes they are approving.
            ->recordUrl(fn (Page $record): string => PageResource::getUrl('edit', [
                'record' => StagedPageReview::copyInReview($record) ?? $record,
            ]))
            ->paginated(false);
    }
}
