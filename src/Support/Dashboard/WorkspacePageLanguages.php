<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Illuminate\Database\Eloquent\Collection;

final class WorkspacePageLanguages
{
    public function matchesLive(Page $page, string $language): bool
    {
        return WorkspaceContext::runWith(null, fn (): bool => Translation::query()
            ->withoutGlobalScope(WorkspaceContextScope::class)
            // This builder macro is registered when the workspace runtime boots.
            // @phpstan-ignore method.notFound
            ->forContext(null)
            ->where('translatable_type', $page->getMorphClass())
            ->where('translatable_id', $page->id)
            ->whereHas('language', fn ($query) => $query->where('code', $language))
            ->exists());
    }

    /**
     * @param  Collection<int, Page>  $pages
     * @param  Collection<int, Workspace>  $workspaces
     * @return list<int>
     */
    public function matchingAcrossWorkspaces(Collection $pages, Collection $workspaces, string $language): array
    {
        if ($pages->isEmpty()) {
            return [];
        }
        $sources = Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('workspace_id', 0)
            ->whereIn('site_id', $pages->pluck('site_id')->unique())
            ->whereIn('uuid', $pages->pluck('uuid')->filter()->unique())->get()
            ->keyBy(fn (Page $page): string => $page->site_id . ':' . $page->uuid);
        $matching = [];
        foreach ($pages->groupBy('workspace_id') as $workspaceId => $workspacePages) {
            $workspace = $workspaces->get($workspaceId);
            if ($workspace instanceof Workspace) {
                $matching = [...$matching, ...$this->matchingIds($workspace, $workspacePages, $language, $sources)];
            }
        }

        return $matching;
    }

    /**
     * @param  Collection<int, Page>  $pages  Authorised pages from one workspace.
     * @param  Collection<string, Page>|null  $sources
     * @return list<int> Matching draft page IDs.
     */
    public function matchingIds(Workspace $workspace, Collection $pages, string $language, ?Collection $sources = null): array
    {
        if ($pages->isEmpty()) {
            return [];
        }

        $sources ??= Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('workspace_id', 0)
            ->whereIn('site_id', $pages->pluck('site_id')->unique())
            ->whereIn('uuid', $pages->pluck('uuid')->filter()->unique())->get()
            ->keyBy(fn (Page $page): string => $page->site_id . ':' . $page->uuid);
        $owners = [];
        foreach ($pages as $page) {
            $owners[$page->id] = [$page->id];
            $source = $sources->get($page->site_id . ':' . $page->uuid);
            if ($source instanceof Page) {
                $owners[$page->id][] = $source->id;
            }
        }
        $ownerIds = array_values(array_unique(array_merge(...array_values($owners))));
        $matchingOwners = WorkspaceContext::runWith($workspace, fn () => Translation::query()->withoutGlobalScope(WorkspaceContextScope::class)
            // This builder macro is registered when the workspace runtime boots.
            // @phpstan-ignore method.notFound
            ->forContext($workspace)
            ->where('translatable_type', $pages->first()->getMorphClass())
            ->whereIn('translatable_id', $ownerIds)
            ->whereHas('language', fn ($query) => $query->where('code', $language))
            ->pluck('translatable_id')->all());

        return array_keys(array_filter($owners, static fn (array $ids): bool => array_intersect($ids, $matchingOwners) !== []));
    }
}
