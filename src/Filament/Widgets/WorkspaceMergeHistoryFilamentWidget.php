<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Widgets;

use Capell\Admin\Concerns\CachesDashboardQuery;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\PublishingStudio\Actions\Dashboard\BuildWorkspaceMergeHistoryAction;
use Capell\PublishingStudio\Data\Dashboard\MergeHistoryEntryData;
use Capell\PublishingStudio\Data\Dashboard\WorkspaceMergeHistoryData;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Filament\Widgets\Widget;
use Livewire\Attributes\Computed;
use Override;
use Spatie\LaravelData\DataCollection;

final class WorkspaceMergeHistoryFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use CachesDashboardQuery;
    use GatedByRoleAndSettings;

    /** Holds the entries as plain values, because Laravel's default cache setting cannot read an object back. */
    public const string CACHE_KEY = 'dashboard:workspace-merge-history-entries';

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['super_admin'];

    protected static string $settingsKey = 'workspace_merge_history';

    protected string $view = 'capell-publishing-studio::widgets.workspace-merge-history';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        return WorkspaceSchema::isShown() && self::canViewCheck();
    }

    #[Computed]
    public function data(): WorkspaceMergeHistoryData
    {
        if (! WorkspaceSchema::isReady()) {
            return new WorkspaceMergeHistoryData(
                entries: MergeHistoryEntryData::collect([], DataCollection::class),
            );
        }

        $entries = $this->cacheQueryResult(
            static fn (): array => BuildWorkspaceMergeHistoryAction::run()->entries->toArray(),
            self::CACHE_KEY,
        );

        return new WorkspaceMergeHistoryData(
            entries: MergeHistoryEntryData::collect($entries, DataCollection::class),
        );
    }
}
