<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Widgets;

use Capell\Admin\Data\MessageData;
use Capell\Admin\Enums\AlertTypeEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Widgets\ResourceAlertsFilamentWidget;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\PublishingStudio\Support\WorkspaceWay;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

/**
 * Names, above the Pages list, the new pages that wait in a workspace. The list shows the published site, so
 * a page that exists only in a workspace is in no row of it. A changed copy of a page that is listed is left out.
 */
class PagesInWorkspacesAlertWidget extends ResourceAlertsFilamentWidget
{
    /** More than this many workspaces would push the list itself out of view. */
    private const int NAMED_WORKSPACES = 3;

    /** @var class-string|null The list this stands above: Pages, or a list of its own kind such as Articles. */
    #[Locked]
    public ?string $resource = null;

    /**
     * @return Collection<string, MessageData>
     */
    protected function buildAlerts(): Collection
    {
        $alerts = collect();

        // Inside a workspace the list shows its pages.
        if (! WorkspaceSchema::isShown() || WorkspaceContext::currentId() !== null) {
            return $alerts;
        }

        $counts = $this->countsByWorkspace();

        foreach ($this->workspaces(array_keys($counts)) as $workspace) {
            $way = WorkspaceWay::to($workspace);

            $alerts->put('workspace-' . $workspace->id, new MessageData(
                message: (string) __('capell-publishing-studio::import.list_waiting', ['workspace' => $workspace->name, 'pages' => $counts[$workspace->id]]),
                type: AlertTypeEnum::Info,
                icon: 'heroicon-o-briefcase',
                action: $way instanceof WorkspaceWay
                    ? Action::make('openWorkspace' . $workspace->id)->label($way->label)->link()->url($way->url)
                    : null,
            ));
        }

        return $alerts;
    }

    /** @return array<int, int> New pages this person may see, by the workspace they wait in. */
    private function countsByWorkspace(): array
    {
        /** @var class-string<PageResource> $resource */
        $resource = $this->resource !== null && is_a($this->resource, PageResource::class, true) ? $this->resource : PageResource::class;
        $query = $resource::getEloquentQuery();
        // The lists of articles and events show this notice too, and theirs are kept in a table of their own.
        $pages = $query->getModel()->getTable();
        $counts = [];

        $rows = $query
            ->setEagerLoads([])
            ->withoutGlobalScope(WorkspaceContextScope::class)
            ->where($pages . '.workspace_id', '>', 0)
            ->whereNull($pages . '.deleted_at')
            ->whereNotExists(static fn (QueryBuilder $query): QueryBuilder => $query->selectRaw('1')
                ->from($pages, 'live_pages')
                ->whereColumn('live_pages.uuid', $pages . '.uuid')
                ->where('live_pages.workspace_id', 0)
                ->whereNull('live_pages.deleted_at'))
            ->reorder()
            ->toBase()
            ->select($pages . '.workspace_id')
            ->selectRaw('count(*) as waiting')
            ->groupBy($pages . '.workspace_id')
            ->get();

        foreach ($rows as $row) {
            if (is_numeric($row->workspace_id) && is_numeric($row->waiting)) {
                $counts[(int) $row->workspace_id] = (int) $row->waiting;
            }
        }

        return $counts;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Workspace>
     */
    private function workspaces(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return WorkspaceAccess::scopeVisibleTo(Workspace::query()->whereKey($ids), auth()->user())
            ->where(static fn (Builder $query): Builder => $query->whereIn('status', [
                WorkspaceStatusEnum::Open->value,
                WorkspaceStatusEnum::InReview->value,
                WorkspaceStatusEnum::Approved->value,
                WorkspaceStatusEnum::Scheduled->value,
            ]))
            ->latest('updated_at')
            ->limit(self::NAMED_WORKSPACES)
            ->get()
            ->filter(static fn (Workspace $workspace): bool => auth()->user()?->can('view', $workspace) === true)
            ->values();
    }
}
