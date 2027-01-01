<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio;

use BackedEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Concerns\HiddenWhileWorkspacesAreOff;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\CompareVersionPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Schemas\WorkspaceForm;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Tables\PublishingStudioTable;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;

class WorkspaceResource extends Resource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge {
        getNavigationBadge as protected getConfiguredNavigationBadge;
    }
    use HiddenWhileWorkspacesAreOff;

    protected static ?string $cluster = PublishingStudioCluster::class;

    // The cluster already contributes the package segment; deriving the slug from the
    // PublishingStudio namespace would repeat it (/admin/publishing-studio/publishing-studio).
    protected static ?string $slug = 'workspaces';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $formConfigurator = WorkspaceForm::class;

    protected static string $tableConfigurator = PublishingStudioTable::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Briefcase;

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-publishing-studio::workspace.record');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-publishing-studio::workspace.records');
    }

    #[Override]
    public static function form(Schema $configurator): Schema
    {
        return static::getFormConfigurator()::configure($configurator);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return static::getTableConfigurator()::configure($table);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return WorkspaceAccess::scopeVisibleTo(parent::getEloquentQuery(), auth()->user())
            ->with([
                'creator',
                'editor',
                'baseVersion',
                'latestPublishEvent',
            ])
            ->whereIn('status', [
                WorkspaceStatusEnum::Open->value,
                WorkspaceStatusEnum::InReview->value,
                WorkspaceStatusEnum::Approved->value,
                WorkspaceStatusEnum::Scheduled->value,
            ])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * The workspaces the table lists by default: its trashed filter hides soft-deleted ones,
     * although the resource query keeps them so they can be restored.
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        return static::getEloquentQuery()->setEagerLoads([])->whereNull('deleted_at');
    }

    /** One tile per active status; each filters the table to that status. */
    #[Override]
    public static function listKitTiles(): array
    {
        $tile = static fn (WorkspaceStatusEnum $status, string $icon, string $color): ListKitTile => ListKitTile::make($status->value)
            ->label($status->getLabel())
            ->icon($icon)
            ->color($color)
            ->query(static fn (Builder $query): Builder => $query->where('status', $status->value))
            ->filters(['status' => ['value' => $status->value]]);

        $stillScheduled = static fn (Builder $query): Builder => $query->whereIn('id', Workspace::query()->withTrashed()->select('id')->stillScheduled());
        $didNotGoLive = static fn (Builder $query): Builder => $query->whereIn('id', Workspace::query()->withTrashed()->select('id')->whichDidNotGoLive());

        $tiles = [
            $tile(WorkspaceStatusEnum::Open, 'heroicon-o-pencil-square', 'primary'),
            $tile(WorkspaceStatusEnum::InReview, 'heroicon-o-eye', 'warning'),
            $tile(WorkspaceStatusEnum::Approved, 'heroicon-o-check-badge', 'success'),
            $tile(WorkspaceStatusEnum::Scheduled, 'heroicon-o-calendar', 'info')
                ->query($stillScheduled),
        ];

        // A tile that nearly always says nought would only take room from the others.
        if (WorkspaceSchema::isReady() && $didNotGoLive(static::listKitQuery())->exists()) {
            $tiles[] = ListKitTile::make(PublishingStudioTable::DID_NOT_GO_LIVE)
                ->label((string) __('capell-publishing-studio::scheduler.did_not_run.label'))
                ->icon('heroicon-o-exclamation-triangle')
                ->color('danger')
                ->query($didNotGoLive)
                ->filters(['status' => ['value' => PublishingStudioTable::DID_NOT_GO_LIVE]]);
        }

        return $tiles;
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'slug', 'description'];
    }

    #[Override]
    public static function canAccess(): bool
    {
        return WorkspaceSchema::isWithinReach() && parent::canAccess();
    }

    #[Override]
    public static function canGloballySearch(): bool
    {
        return WorkspaceSchema::isShown() && parent::canGloballySearch();
    }

    public static function getNavigationBadge(): ?string
    {
        return WorkspaceSchema::isReady() ? static::getConfiguredNavigationBadge() : null;
    }

    /**
     * @return class-string<Workspace>
     */
    #[Override]
    public static function getModel(): string
    {
        return Workspace::class;
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.workspace.icon', static::$navigationIcon);
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.workspace.active_icon', static::$activeNavigationIcon);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManagePublishingStudio::route('/'),
            'compare' => CompareVersionPage::route('/{record}/compare'),
        ];
    }
}
