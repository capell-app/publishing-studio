<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Workspace;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Throwable;

final class WorkspaceAccess
{
    /**
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    public static function scopeVisibleTo(Builder $query, ?Authenticatable $actor): Builder
    {
        if (! $actor instanceof Authenticatable) {
            return $query->whereRaw('1 = 0');
        }

        if (SiteScope::isGlobalActor($actor)) {
            return $query;
        }

        $siteIds = self::assignedSiteIds($actor);

        $siteIds = $siteIds->map(static fn (mixed $siteId): int => $siteId)->all();

        $pageTable = (new Page)->getTable();
        $workspaceTable = $query->getModel()->getTable();
        $actorIdentifier = $actor->getAuthIdentifier();

        return $query
            ->where(function (Builder $workspaceQuery) use ($actorIdentifier, $pageTable, $siteIds, $workspaceTable): void {
                $workspaceQuery
                    // A workspace with no linked pages has no site to scope by
                    // yet. That window belongs to its creator alone; every other
                    // site-scoped actor is excluded rather than failing open.
                    ->where(function (Builder $workspaceQuery) use ($actorIdentifier, $pageTable, $workspaceTable): void {
                        $workspaceQuery
                            ->whereNotExists(function (QueryBuilder $pageQuery) use ($pageTable, $workspaceTable): void {
                                $pageQuery
                                    ->selectRaw('1')
                                    ->from($pageTable)
                                    ->whereColumn($pageTable . '.workspace_id', $workspaceTable . '.id');
                            })
                            ->whereNotNull($workspaceTable . '.created_by')
                            ->where($workspaceTable . '.created_by', $actorIdentifier);
                    })
                    ->when($siteIds !== [], function (Builder $workspaceQuery) use ($pageTable, $siteIds, $workspaceTable): void {
                        $workspaceQuery
                            ->orWhere(function (Builder $workspaceQuery) use ($pageTable, $siteIds, $workspaceTable): void {
                                $workspaceQuery
                                    ->whereExists(function (QueryBuilder $pageQuery) use ($pageTable, $siteIds, $workspaceTable): void {
                                        $pageQuery
                                            ->selectRaw('1')
                                            ->from($pageTable)
                                            ->whereColumn($pageTable . '.workspace_id', $workspaceTable . '.id')
                                            ->whereIn($pageTable . '.site_id', $siteIds);
                                    })
                                    ->whereNotExists(function (QueryBuilder $pageQuery) use ($pageTable, $siteIds, $workspaceTable): void {
                                        $pageQuery
                                            ->selectRaw('1')
                                            ->from($pageTable)
                                            ->whereColumn($pageTable . '.workspace_id', $workspaceTable . '.id')
                                            ->where(function (QueryBuilder $pageQuery) use ($pageTable, $siteIds): void {
                                                $pageQuery
                                                    ->whereNull($pageTable . '.site_id')
                                                    ->orWhereNotIn($pageTable . '.site_id', $siteIds);
                                            });
                                    });
                            });
                    });
            });
    }

    /**
     * The same for workspaces that are published. Their pages have left them, so the record of the publish says which
     * pages those were. One that published no page belongs to the person who made it.
     *
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    public static function scopePublishedVisibleTo(Builder $query, ?Authenticatable $actor): Builder
    {
        if (! $actor instanceof Authenticatable) {
            return $query->whereRaw('1 = 0');
        }

        if (SiteScope::isGlobalActor($actor)) {
            return $query;
        }

        $siteIds = self::assignedSiteIds($actor)->all();
        $page = new Page;
        $workspaceKey = $query->getModel()->getQualifiedKeyName();
        $publishedPages = static fn (): Builder => PublishingRevision::query()
            ->select('id')
            ->whereColumn('workspace_id', $workspaceKey)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereIn('revisionable_type', array_unique([Page::class, $page->getMorphClass()]));
        // Pages in the bin count as well. A page that is gone for good no longer says where it was, so it counts as elsewhere.
        $pagesOnTheirSites = Page::query()->withoutGlobalScopes()->select('id')->whereIn('site_id', $siteIds);

        return $query->where(static fn (Builder $visible): Builder => $visible
            ->where(static fn (Builder $theirs): Builder => $theirs
                ->whereExists($publishedPages())
                ->whereNotExists($publishedPages()->whereNotIn('revisionable_id', $pagesOnTheirSites)))
            ->orWhere(static fn (Builder $withoutPages): Builder => $withoutPages
                ->whereNotExists($publishedPages())
                ->where($query->getModel()->qualifyColumn('created_by'), $actor->getAuthIdentifier())));
    }

    /**
     * Open and published workspaces together, each by where its pages are or were.
     *
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    public static function scopeOpenOrPublishedVisibleTo(Builder $query, ?Authenticatable $actor): Builder
    {
        if ($actor instanceof Authenticatable && SiteScope::isGlobalActor($actor)) {
            return $query;
        }

        $status = $query->getModel()->qualifyColumn('status');

        return $query->where(static fn (Builder $visible): Builder => $visible
            ->where(static fn (Builder $open): Builder => self::scopeVisibleTo($open->where($status, '!=', WorkspaceStatusEnum::Published->value), $actor))
            ->orWhere(static fn (Builder $published): Builder => self::scopePublishedVisibleTo($published->where($status, WorkspaceStatusEnum::Published->value), $actor)));
    }

    public static function actorCanUseWorkspace(Authenticatable $actor, Workspace $workspace): bool
    {
        if (SiteScope::isGlobalActor($actor)) {
            return true;
        }

        if (! self::workspaceHasPageRows($workspace)) {
            // A workspace with no linked pages has nothing to derive a site
            // from yet — this is the normal state immediately after creation,
            // before the creator's first page is attached. Only the actor who
            // created it gets to use it in that window; every other
            // site-scoped actor is denied rather than failing open.
            return self::isWorkspaceCreator($actor, $workspace);
        }

        return self::scopeVisibleTo(
            Workspace::query()->withoutGlobalScopes()->whereKey($workspace->getKey()),
            $actor,
        )->exists();
    }

    /**
     * The same question for a workspace whose pages have left it, as they do when it is published.
     *
     * @param  list<int>  $siteIds  where those pages are
     */
    public static function actorWorksOnEvery(Authenticatable $actor, array $siteIds): bool
    {
        return SiteScope::isGlobalActor($actor)
            || ($siteIds !== [] && array_diff($siteIds, self::assignedSiteIds($actor)->all()) === []);
    }

    /**
     * Whether the person may roll back on every site that changes, whichever one they are working on now.
     *
     * @param  Closure(): RecordSites  $changed  not asked for a global administrator
     */
    public static function actorMayRollBackOn(Authenticatable $actor, Closure $changed): bool
    {
        return SiteScope::isGlobalActor($actor)
            || $changed()->sites()->every(static fn (Site $site): bool => CapellAbility::allowsOnSite($actor, PublishingStudioPermission::RollbackWorkspace->value, $site));
    }

    private static function isWorkspaceCreator(Authenticatable $actor, Workspace $workspace): bool
    {
        $createdBy = $workspace->created_by;

        if (! is_int($createdBy) && ! is_string($createdBy)) {
            return false;
        }

        $identifier = $actor->getAuthIdentifier();

        if (! is_int($identifier) && ! is_string($identifier)) {
            return false;
        }

        // Compared as strings so a non-numeric auth identifier cannot collapse
        // to 0 and match an unrelated workspace.
        return (string) $createdBy === (string) $identifier;
    }

    /** @return Collection<int, int> */
    private static function assignedSiteIds(Authenticatable $actor): Collection
    {
        try {
            $siteIds = resolve(UserAccess::class)->assignedSiteIds($actor);
        } catch (Throwable) {
            return collect();
        }

        return $siteIds;
    }

    private static function workspaceHasPageRows(Workspace $workspace): bool
    {
        return Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspace->getKey())
            ->exists();
    }
}
