<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Tables;

use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Actions\Dashboard\ScopeWorkspaceReviewQueueAction;
use Capell\PublishingStudio\Actions\DescribeSchedulerFailureAction;
use Capell\PublishingStudio\Contracts\WorkspaceTableActionContributor;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ApproveAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\CompareAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PreviewAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PublishAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RejectAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RequestChangesAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RetryMissedPublishAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RollbackAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SaveAsDraftAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ScheduleAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SchedulerMetadataAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SignOffsAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SubmitForApprovalAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\UnscheduleAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ValidateAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPages;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Override;

class PublishingStudioTable implements TableConfigurator
{
    /** The status filter's answer for workspaces whose scheduled moment passed without them. */
    public const string DID_NOT_GO_LIVE = 'did_not_go_live';

    #[Override]
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns(static::getTableColumns())
            ->recordActions([
                // Beside the row's menu and not in it: whoever comes from the message looks for it.
                RetryMissedPublishAction::make()->icon(null),
                ActionGroup::make(static::getRecordActions())->color('gray'),
            ])
            ->filters([
                Filter::make('id')
                    ->schema([
                        TextInput::make('value')->label(__('capell-admin::table.id'))->integer()->minValue(1),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['value'] ?? null), fn (Builder $query): Builder => $query->whereKey($data['value'])))
                    ->indicateUsing(fn (array $data): ?string => filled($data['value'] ?? null)
                        ? __('capell-admin::table.id') . ': ' . $data['value']
                        : null),
                ...(class_exists(DashboardSiteEvaluator::class) ? [Filter::make('dashboard_scope')
                    ->schema([
                        Select::make('site_id')->label(__('capell-admin::form.site'))
                            ->options(fn (): array => SiteAccess::current()->query(Site::class)->orderBy('name')->pluck('name', 'id')->all()),
                        Select::make('language')->label(__('capell-admin::form.language'))
                            ->options(fn (): array => Language::query()->enabled()->orderBy('name')->pluck('name', 'code')->all()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $siteId = $data['site_id'] ?? null;
                        $language = $data['language'] ?? null;
                        if (blank($siteId) && blank($language)) {
                            return $query;
                        }
                        if (($siteId !== null && $siteId !== '' && (! is_numeric($siteId) || (int) $siteId < 1))
                            || ($language !== null && $language !== '' && ! is_string($language))) {
                            return $query->whereRaw('1 = 0');
                        }
                        $actor = auth()->user();
                        if (! $actor instanceof Authenticatable) {
                            return $query->whereRaw('1 = 0');
                        }
                        $siteIds = SiteAccess::current()->query(Site::class)
                            ->when(filled($siteId), fn (Builder $sites): Builder => $sites->whereKey((int) $siteId))
                            ->pluck('id');
                        $workspaceIds = [];
                        foreach ($siteIds as $allowedSiteId) {
                            if (! is_numeric($allowedSiteId)) {
                                continue;
                            }
                            $items = resolve(DashboardSiteEvaluator::class)->run($actor, (int) $allowedSiteId, fn (): array => resolve(WorkspaceDashboardPages::class)->forSite($actor, (int) $allowedSiteId, filled($language) ? $language : null));
                            foreach ($items as $item) {
                                $workspaceIds[] = $item['workspace']->id;
                            }
                        }

                        return $query->whereIn('id', array_unique($workspaceIds));
                    })] : []),
                SelectFilter::make('status')
                    ->label(__('capell-admin::table.status'))
                    ->options(static fn (): array => [
                        ...array_column(array_map(
                            static fn (WorkspaceStatusEnum $status): array => ['value' => $status->value, 'label' => $status->getLabel()],
                            WorkspaceStatusEnum::cases(),
                        ), 'label', 'value'),
                        self::DID_NOT_GO_LIVE => __('capell-publishing-studio::scheduler.did_not_run.label'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Workspace> $query */
                        return match ($data['value'] ?? null) {
                            null, '' => $query,
                            self::DID_NOT_GO_LIVE => $query->whichDidNotGoLive(),
                            WorkspaceStatusEnum::Scheduled->value => $query->stillScheduled(),
                            default => $query->where('status', $data['value']),
                        };
                    }),
                SelectFilter::make('review_assignment')
                    ->label(__('capell-publishing-studio::workspace.dashboard_review_assignment'))
                    ->options([
                        'assigned' => __('capell-publishing-studio::workspace.dashboard_assigned_reviews'),
                        'shared' => __('capell-publishing-studio::workspace.dashboard_shared_reviews'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => ScopeWorkspaceReviewQueueAction::run(
                        $query,
                        auth()->user(),
                        is_string($data['value'] ?? null) ? $data['value'] : '',
                    )),
                SelectFilter::make('kind')
                    ->label(__('capell-publishing-studio::workspace.kind_label'))
                    ->options(WorkspaceKindEnum::class),
                SelectFilter::make('created_by')
                    ->label(__('capell-admin::table.created_by'))
                    ->relationship('creator', 'name')
                    ->searchable()
                    ->preload(),
                TrashedFilter::make(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->modalHeading(__('capell-publishing-studio::workspace.delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-publishing-studio::workspace.delete_bulk_modal.description', ['days' => Workspace::DAYS_TO_RESTORE])),
                ForceDeleteBulkAction::make()
                    ->modalHeading(__('capell-publishing-studio::workspace.force_delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-publishing-studio::workspace.force_delete_bulk_modal.description')),
                RestoreBulkAction::make(),
            ])
            ->emptyStateHeading(__('capell-publishing-studio::workspace.none_yet'));
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected static function getRecordActions(): array
    {
        return [
            EditAction::make()
                ->modalWidth(Width::ScreenLarge)
                ->slideOver()
                ->hidden(fn (Workspace $record): bool => $record->trashed()),
            SaveAsDraftAction::make(),
            SubmitForApprovalAction::make(),
            ApproveAction::make(),
            SignOffsAction::make(),
            RequestChangesAction::make(),
            RejectAction::make(),
            PublishAction::make(),
            ScheduleAction::make(),
            SchedulerMetadataAction::make(),
            UnscheduleAction::make(),
            PreviewAction::make(),
            ...static::getContributorRecordActions(),
            ValidateAction::make(),
            CompareAction::make(),
            RollbackAction::make(),
            ActionGroup::make([
                DeleteAction::make()
                    ->modalHeading(__('capell-publishing-studio::workspace.delete_modal.heading'))
                    ->modalDescription(__('capell-publishing-studio::workspace.delete_modal.description', ['days' => Workspace::DAYS_TO_RESTORE])),
                RestoreAction::make(),
            ])
                ->dropdown(false)
                ->color('gray'),
        ];
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected static function getContributorRecordActions(): array
    {
        /** @var iterable<WorkspaceTableActionContributor> $contributors */
        $contributors = app()->tagged(WorkspaceTableActionContributor::TAG);

        $actions = [];

        foreach ($contributors as $contributor) {
            array_push($actions, ...$contributor->actions());
        }

        return $actions;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            NameColumn::make('name')
                ->icon(fn (Workspace $record): string => $record->color !== null && $record->color !== ''
                    ? 'heroicon-m-circle-stack'
                    : '')
                ->description(fn (Workspace $record): ?string => $record->description)
                ->wrap()
                ->searchable([
                    'name',
                    'slug',
                    'description',
                ]),
            TextColumn::make('status')
                ->label(__('capell-admin::table.status'))
                ->badge()
                ->formatStateUsing(fn (Workspace $record): string => $record->statusLabel())
                ->icon(fn (Workspace $record): Heroicon => $record->didNotGoLive() ? Heroicon::OutlinedExclamationTriangle : $record->status->getIcon())
                ->color(fn (Workspace $record): string => $record->didNotGoLive() ? 'danger' : $record->status->getColor())
                ->description(fn (Workspace $record): ?string => $record->didNotGoLive() ? DescribeSchedulerFailureAction::run($record->latestPublishEvent) : null)
                ->wrap()
                ->sortable(),
            TextColumn::make('kind')
                ->label(__('capell-publishing-studio::workspace.kind_label'))
                ->badge()
                ->color(fn (Workspace $record): string => $record->kind->getColor() ?? 'gray')
                ->icon(function (Workspace $record): string {
                    $icon = $record->kind->getIcon();

                    if ($icon instanceof Heroicon) {
                        return 'heroicon-' . $icon->value;
                    }

                    return $icon;
                })
                ->sortable(),
            TextColumn::make('latestApproval.notes')
                ->label(__('capell-admin::table.latest_review_note'))
                ->wrapHeader()
                ->wrap()
                ->placeholder('—')
                ->limit(80)
                ->tooltip(fn (Workspace $record): ?string => $record->latestApproval?->notes)
                ->description(fn (Workspace $record): ?string => $record->latestApproval?->action?->getLabel())
                ->toggleable(),
            TextColumn::make('creator.name')
                ->label(__('capell-publishing-studio::workspace.owner_column'))
                ->toggleable(),
            DateColumn::make('updated_at'),
            DateColumn::make('created_at')
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('deleted_at')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }
}
