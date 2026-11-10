<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardActivityContributor;
use Capell\Admin\Data\Dashboard\DashboardActivityItemData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Override;
use Spatie\Activitylog\Models\Activity;

final class WorkspaceDashboardActivityContributor implements DashboardActivityContributor
{
    /** @param list<string> $retainedKeys */
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, ?string $language, int $limit, array $retainedKeys = []): array
    {
        if (! WorkspaceSchema::isReady() || ! WorkspaceSchema::hasTable((new WorkspaceApproval)->getTable()) || ($limit <= 0 && $retainedKeys === [])) {
            return [];
        }

        $items = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            foreach ($evaluator->run($actor, $candidate, fn (): array => $this->forSite($actor, $candidate, $language, max(0, $limit), $retainedKeys)) as $item) {
                $items[$item->key] ??= $item;
            }
        }

        $items = array_values($items);
        usort($items, static fn (DashboardActivityItemData $left, DashboardActivityItemData $right): int => [$right->occurredAt, $right->key] <=> [$left->occurredAt, $left->key]);
        $visible = array_slice($items, 0, max(0, $limit));
        $seen = array_fill_keys(array_map(static fn (DashboardActivityItemData $item): string => $item->key, $visible), true);
        foreach ($items as $item) {
            if (in_array($item->key, $retainedKeys, true) && ! isset($seen[$item->key])) {
                $visible[] = $item;
            }
        }

        return $visible;
    }

    /** @param list<string> $retainedKeys
     * @return list<DashboardActivityItemData>
     */
    private function forSite(Authenticatable $actor, int $siteId, ?string $language, int $limit, array $retainedKeys): array
    {
        if (! Gate::forUser($actor)->allows('viewAny', Activity::class)) {
            return [];
        }

        $workspaces = [];
        $pages = [];
        foreach (resolve(WorkspaceDashboardPages::class)->forSite($actor, $siteId, $language) as $entry) {
            $page = $entry['page'];
            if ($page->site === null) {
                continue;
            }

            $workspaces[$entry['workspace']->id] ??= $entry;
            $pages[$page->id] = $entry;
        }

        $items = [];
        $reviewIds = $this->retainedIds($retainedKeys, 'workspace-review-');
        $publishIds = $this->retainedIds($retainedKeys, 'workspace-publish-');
        $sitePages = SiteAccess::forActor($actor)->scope(Page::query()->withoutGlobalScopes())->whereNull('deleted_at')->where('workspace_id', 0)->where('site_id', $siteId)
            ->when($language !== null, fn (Builder $query): Builder => $query->whereHas(TableName::resolve('translations') . '.language', fn (Builder $query): Builder => $query->where('code', $language)));
        $historyIds = [];
        if (WorkspaceSchema::hasTable((new PublishingRevision)->getTable()) && resolve(WorkspaceDashboardHistoryAccess::class)->allows($actor)) {
            $candidateWorkspaces = PublishingRevision::query()->where('event_type', PublishingRevisionEventEnum::Published->value)
                ->whereIn('revisionable_type', array_unique([Page::class, (new Page)->getMorphClass()]))
                ->where(function (Builder $query) use ($sitePages): void {
                    $query->whereIn('revisionable_id', (clone $sitePages)->select('id'))
                        ->orWhereIn('revisionable_uuid', (clone $sitePages)->select('uuid'));
                })->select('workspace_id');
            $historyQuery = WorkspaceApproval::query()->whereIn('workspace_id', $candidateWorkspaces)
                ->whereNotNull('actionable_type')->whereNotNull('actionable_id');
            $historyIds = (clone $historyQuery)->latest('created_at')->latest('id')->limit($limit)->pluck('workspace_id')->all();
            if ($reviewIds !== []) {
                $historyIds = [...$historyIds, ...(clone $historyQuery)->whereKey($reviewIds)->pluck('workspace_id')->all()];
            }

            $publishQuery = PublishingRevision::query()->whereIn('workspace_id', $candidateWorkspaces)
                ->where('event_type', PublishingRevisionEventEnum::Published->value)
                ->whereIn('revisionable_type', array_unique([Page::class, (new Page)->getMorphClass()]))
                ->where(fn (Builder $query): Builder => $query->whereIn('revisionable_id', (clone $sitePages)->select('id'))->orWhereIn('revisionable_uuid', (clone $sitePages)->select('uuid')))
                ->whereNotNull('actor_type')->whereNotNull('actor_id');
            $historyIds = [...$historyIds, ...(clone $publishQuery)->latest('created_at')->latest('id')->limit($limit)->pluck('workspace_id')->all()];
            if ($publishIds !== []) {
                $historyIds = [...$historyIds, ...(clone $publishQuery)->whereKey($publishIds)->pluck('workspace_id')->all()];
            }

            $workspaceIds = [];
            foreach ($historyIds as $id) {
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $workspaceIds[] = (int) $id;
                }
            }

            $workspaces += resolve(WorkspaceDashboardHistoryAccess::class)->entries($actor, $siteId, $sitePages, $workspaceIds);
        }

        $query = WorkspaceApproval::query()->whereIn('workspace_id', array_keys($workspaces))
            ->whereNotNull('actionable_type')->whereNotNull('actionable_id')->with('actionable');
        $events = (clone $query)->latest('created_at')->latest('id')->limit($limit)->get()->keyBy('id');
        if ($reviewIds !== []) {
            foreach ((clone $query)->whereKey($reviewIds)->get() as $event) {
                $events->put($event->id, $event);
            }
        }

        foreach ($events as $event) {
            $entry = $workspaces[$event->workspace_id] ?? null;
            if ($entry === null || ! $event->actionable instanceof Authenticatable || $event->created_at === null) {
                continue;
            }

            $page = $entry['page'];
            if ($page->site === null) {
                continue;
            }

            $workspace = $entry['workspace'];
            $name = $event->actionable->getAttribute('name');
            $items[] = new DashboardActivityItemData(
                key: 'workspace-review-' . $event->id,
                siteId: $siteId,
                siteName: $page->site->name,
                title: $workspace->name,
                actor: is_string($name) ? $name : (string) __('capell-publishing-studio::workspace.dashboard_unknown_submitter'),
                event: 'updated',
                occurredAt: $event->created_at->toIso8601String(),
                url: $workspace->status === WorkspaceStatusEnum::Published
                    ? (Gate::forUser($actor)->allows('update', $page) ? WorkspaceDashboardUrl::withSite(GetEditPageResourceUrlAction::run($page), $siteId) : null)
                    : WorkspaceResource::getUrl('compare', ['record' => $workspace, 'site_id' => $siteId]),
                pageId: $page->id,
                eventLabel: (string) __('capell-publishing-studio::workspace.dashboard_activity_' . $event->action->value),
            );
        }

        if (! WorkspaceSchema::hasTable((new PublishingRevision)->getTable())) {
            return $items;
        }

        $query = PublishingRevision::query()->whereIn('workspace_id', array_keys($workspaces))
            ->whereIn('revisionable_type', array_unique([Page::class, (new Page)->getMorphClass()]))
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->where(fn (Builder $query): Builder => $query->whereIn('revisionable_id', (clone $sitePages)->select('id'))->orWhereIn('revisionable_uuid', (clone $sitePages)->select('uuid')))
            ->whereNotNull('actor_type')->whereNotNull('actor_id')->with('actor');
        $revisions = (clone $query)->latest('created_at')->latest('id')->limit($limit)->get()->keyBy('id');
        if ($publishIds !== []) {
            foreach ((clone $query)->whereKey($publishIds)->get() as $revision) {
                $revisions->put($revision->id, $revision);
            }
        }

        foreach ($revisions as $revision) {
            $entry = $workspaces[$revision->workspace_id] ?? null;
            if ($entry === null || $entry['workspace']->status !== WorkspaceStatusEnum::Published
                || ! $revision->actor instanceof Authenticatable || $revision->created_at === null) {
                continue;
            }

            $page = $entry['pages'][$revision->revisionable_id] ?? $entry['page'];
            if (($revision->revisionable_uuid !== null && $revision->revisionable_uuid !== $page->uuid)
                || ($revision->revisionable_uuid === null && $revision->revisionable_id !== $page->id)
                || $page->site === null) {
                continue;
            }

            $name = $revision->actor->getAttribute('name');
            $items[] = new DashboardActivityItemData(
                key: 'workspace-publish-' . $revision->id,
                siteId: $siteId,
                siteName: $page->site->name,
                title: $page->name,
                actor: is_string($name) ? $name : (string) __('capell-publishing-studio::workspace.dashboard_unknown_submitter'),
                event: 'updated',
                occurredAt: $revision->created_at->toIso8601String(),
                url: Gate::forUser($actor)->allows('update', $page) ? WorkspaceDashboardUrl::withSite(GetEditPageResourceUrlAction::run($page), $siteId) : null,
                pageId: $page->id,
                eventLabel: (string) __('capell-publishing-studio::workspace.dashboard_activity_published'),
            );
        }

        return $items;
    }

    /** @param list<string> $keys
     * @return list<int>
     */
    private function retainedIds(array $keys, string $prefix): array
    {
        $ids = [];
        foreach ($keys as $key) {
            if (str_starts_with($key, $prefix)) {
                $value = substr($key, strlen($prefix));
                if (ctype_digit($value) && (int) $value > 0) {
                    $ids[] = (int) $value;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
