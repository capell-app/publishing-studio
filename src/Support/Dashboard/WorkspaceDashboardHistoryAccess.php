<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

final class WorkspaceDashboardHistoryAccess
{
    use ResolvesShieldPermission;

    public function allows(Authenticatable $actor): bool
    {
        if (! Gate::forUser($actor)->allows('viewAny', Workspace::class)) {
            return false;
        }
        if (SiteAccess::forActor($actor)->isGlobal()) {
            return true;
        }
        try {
            return resolve(UserAccess::class)->hasPermission($actor, self::permission('view', 'Workspace'));
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /** @param Builder<Page> $sitePages
     * @param  list<int>  $workspaceIds
     * @return array<int, array{page: Page, workspace: Workspace, pages: array<int, Page>}>
     */
    public function entries(Authenticatable $actor, int $siteId, Builder $sitePages, array $workspaceIds): array
    {
        $workspaceIds = array_values(array_unique($workspaceIds));
        if ($workspaceIds === []) {
            return [];
        }
        $workspaces = Workspace::query()->where('status', WorkspaceStatusEnum::Published)->whereIn('id', $workspaceIds)->get()->keyBy('id');
        $revisions = PublishingRevision::query()->whereIn('workspace_id', $workspaces->keys())
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereIn('revisionable_type', array_unique([Page::class, (new Page)->getMorphClass()]))->get()->groupBy('workspace_id');
        $livePages = SiteAccess::forActor($actor, acrossAssignedSites: true)->scope(Page::query()->withoutGlobalScopes())->whereNull('deleted_at')->where('workspace_id', 0)
            ->where(function (Builder $query) use ($revisions): void {
                $all = $revisions->flatten();
                $query->whereIn('id', $all->pluck('revisionable_id'))->orWhereIn('uuid', $all->pluck('revisionable_uuid')->filter());
            })->with(['site', 'blueprint'])->get();
        $sitePageIds = (clone $sitePages)->whereIn('id', $livePages->modelKeys())->pluck('id')->all();
        $result = [];
        foreach ($workspaces as $workspace) {
            $workspaceRevisions = $revisions->get($workspace->id);
            if ($workspaceRevisions === null || $workspaceRevisions->isEmpty()) {
                continue;
            }
            $matched = [];
            $representative = null;
            foreach ($workspaceRevisions as $revision) {
                $page = $livePages->first(fn (Page $candidate): bool => $revision->revisionable_uuid !== null
                    ? $candidate->uuid === $revision->revisionable_uuid : $candidate->id === $revision->revisionable_id);
                if (! $page instanceof Page || $page->blueprint === null || ! resolve(DashboardSiteEvaluator::class)->run($actor, (int) $page->site_id, fn (): bool => Gate::forUser($actor)->allows('view', $page))) {
                    continue 2;
                }
                $matched[$revision->revisionable_id] = $page;
                if ((int) $page->site_id === $siteId && in_array($page->id, $sitePageIds, true)) {
                    $representative ??= $page;
                }
            }
            if ($representative instanceof Page) {
                $result[$workspace->id] = ['page' => $representative, 'workspace' => $workspace, 'pages' => $matched];
            }
        }

        return $result;
    }
}
