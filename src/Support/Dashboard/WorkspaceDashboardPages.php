<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class WorkspaceDashboardPages
{
    /** @return list<array{page: Page, workspace: Workspace}> */
    public function forSite(Authenticatable $actor, int $siteId, ?string $language, ?int $pageId = null): array
    {
        if (! Gate::forUser($actor)->allows('viewAny', Workspace::class)
            || ! Gate::forUser($actor)->allows('viewAny', Page::class)) {
            return [];
        }
        $siteWorkspaces = Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('site_id', $siteId)->when($pageId !== null, fn (Builder $query): Builder => $query->whereKey($pageId))->select('workspace_id');
        $workspaces = WorkspaceAccess::scopeVisibleTo(Workspace::query()->whereIn('id', $siteWorkspaces), $actor)->get()
            ->filter(fn (Workspace $workspace): bool => Gate::forUser($actor)->allows('view', $workspace))->keyBy('id');
        $pages = Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('site_id', $siteId)
            ->whereIn('workspace_id', $workspaces->keys())->when($pageId !== null, fn (Builder $query): Builder => $query->whereKey($pageId))
            ->with(['site', 'blueprint', 'layout'])->get()
            ->filter(fn (Page $page): bool => Gate::forUser($actor)->allows('view', $page));
        if ($language !== null) {
            $matching = resolve(WorkspacePageLanguages::class)->matchingAcrossWorkspaces($pages, $workspaces, $language);
            $pages = $pages->whereIn('id', $matching);
        }
        $result = [];
        foreach ($pages as $page) {
            $workspace = $workspaces->get($page->workspace_id);
            if ($workspace instanceof Workspace && $page->site instanceof Site && Gate::forUser($actor)->allows('view', $page)) {
                $result[] = ['page' => $page, 'workspace' => $workspace];
            }
        }

        return $result;
    }
}
