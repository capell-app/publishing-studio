<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\Admin\Actions\Dashboard\ResolveDashboardSiteTimezoneAction;
use Capell\Admin\Data\Dashboard\DashboardWorkData;
use Capell\Admin\Data\Dashboard\DashboardWorkItemData;
use Capell\Admin\Support\Dashboard\DashboardDeadline;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardUrl;
use Capell\PublishingStudio\Support\Dashboard\WorkspacePageLanguages;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildDashboardWorkAction
{
    use AsFake;
    use AsObject;

    /** @param list<int> $retainedPageIds */
    public function handle(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardWorkData
    {
        if (! WorkspaceSchema::isReady() || ! Schema::hasTable((new WorkspaceApproval)->getTable())) {
            return new DashboardWorkData(false, 0, []);
        }
        $items = [];
        $total = 0;
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $data = $evaluator->run($actor, $candidate, fn (): DashboardWorkData => $this->handleSite($actor, $candidate, PHP_INT_MAX, $language));
            $items = [...$items, ...$data->items];
            $total += $data->total;
        }
        usort($items, static fn (DashboardWorkItemData $left, DashboardWorkItemData $right): int => [
            DashboardDeadline::timestamp($left->deadline), $left->reason === 'changes_requested' ? 0 : 1, $left->pageId,
        ] <=> [
            DashboardDeadline::timestamp($right->deadline), $right->reason === 'changes_requested' ? 0 : 1, $right->pageId,
        ]);
        $visible = array_slice($items, 0, max(0, $limit));
        $seen = array_fill_keys(array_map(static fn (DashboardWorkItemData $item): int => $item->pageId, $visible), true);
        foreach ($items as $item) {
            if (in_array($item->pageId, $retainedPageIds, true) && ! isset($seen[$item->pageId])) {
                $visible[] = $item;
            }
        }

        return new DashboardWorkData(true, $total, $visible, resolve(WorkspaceDashboardUrl::class)->queue($actor, $siteId, $language, [
            'created_by' => ['value' => $actor->getAuthIdentifier()], 'status' => ['value' => WorkspaceStatusEnum::Open->value],
        ]));
    }

    private function handleSite(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null): DashboardWorkData
    {
        if (! WorkspaceSchema::isReady() || ! Schema::hasTable((new WorkspaceApproval)->getTable())) {
            return new DashboardWorkData(false, 0, []);
        }

        if (! Gate::forUser($actor)->allows('viewAny', Workspace::class)
            || ! Gate::forUser($actor)->allows('viewAny', Page::class)) {
            return new DashboardWorkData(true, 0, []);
        }

        $workspaces = WorkspaceAccess::scopeVisibleTo(Workspace::query(), $actor)
            ->where('status', WorkspaceStatusEnum::Open)
            ->where('created_by', $actor->getAuthIdentifier())
            ->with('latestApproval')
            ->get()->filter(fn (Workspace $workspace): bool => Gate::forUser($actor)->allows('view', $workspace))
            ->keyBy('id');

        $pages = Page::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('workspace_id', $workspaces->keys())
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId))

            ->with('site')
            ->latest('updated_at')->orderBy('id')
            ->get()->filter(fn (Page $page): bool => Gate::forUser($actor)->allows('view', $page));

        if ($language !== null) {
            $matching = resolve(WorkspacePageLanguages::class)->matchingAcrossWorkspaces($pages, $workspaces, $language);
            $pages = $pages->whereIn('id', $matching);
        }
        $items = [];
        foreach ($pages as $page) {
            if (! $page->site instanceof Site) {
                continue;
            }
            $workspace = $workspaces->get($page->workspace_id);
            $timezone = resolve(ResolveDashboardSiteTimezoneAction::class)->handle($page->site);
            $items[] = new DashboardWorkItemData(
                pageId: $page->id,
                siteId: (int) $page->site_id,
                siteName: $page->site->name,
                title: $page->name,
                reason: $workspace?->latestApproval?->action === WorkspaceApprovalActionEnum::ChangesRequested ? 'changes_requested' : 'draft',
                deadline: $workspace?->publish_at?->setTimezone($timezone)->toIso8601String(),
                timezone: $timezone,
                updatedAt: $page->updated_at?->toIso8601String(),
                editUrl: Gate::forUser($actor)->allows('update', $page) ? WorkspaceDashboardUrl::withSite(GetEditPageResourceUrlAction::run($page), (int) $page->site_id) : null,
            );
        }

        usort($items, static fn (DashboardWorkItemData $left, DashboardWorkItemData $right): int => [
            DashboardDeadline::timestamp($left->deadline),
            $left->reason === 'changes_requested' ? 0 : 1,
        ] <=> [
            DashboardDeadline::timestamp($right->deadline),
            $right->reason === 'changes_requested' ? 0 : 1,
        ]);

        return new DashboardWorkData(true, count($items), array_slice($items, 0, max(0, $limit)));
    }
}
