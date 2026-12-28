<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages\Tables;

use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\PublishingStudio\Actions\DashboardReports\BuildActivityTrailQueryAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;

class ActivityTrailTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return $table
            // The report arrives newest first, which would outrank any order the person chooses here.
            ->query(fn (): Builder => resolve(BuildActivityTrailQueryAction::class)->handle()->reorder())
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('capell-publishing-studio::workflow.activity_trail_empty'))
            ->columns([
                TextColumn::make('subject_type')
                    ->label(__('capell-publishing-studio::workflow.activity_trail_table.model'))
                    ->formatStateUsing(fn (string $state): string => class_basename($state)),
                TextColumn::make('event')
                    ->label(__('capell-publishing-studio::workflow.activity_trail_table.event'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'created' => 'success',
                        'updated' => 'info',
                        'deleted' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('causer.name')
                    ->label(__('capell-publishing-studio::workflow.activity_trail_table.actor')),
                TextColumn::make('created_at')
                    ->label(__('capell-publishing-studio::workflow.activity_trail_table.timestamp'))
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable(),
            ])
            ->striped()
            ->paginated();
    }
}
