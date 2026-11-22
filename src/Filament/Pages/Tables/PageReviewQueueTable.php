<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages\Tables;

use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\PublishingStudio\Actions\Review\BuildPageReviewQueueQueryAction;
use Capell\PublishingStudio\Filament\Actions\Review\ApprovePageReviewAction;
use Capell\PublishingStudio\Filament\Actions\Review\RequestPageReviewChangesAction;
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
            ->emptyStateDescription(__('capell-publishing-studio::review.queue.empty_description'))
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
            ->paginated(false);
    }
}
