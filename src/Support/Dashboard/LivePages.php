<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;

/**
 * The pages that visitors see, and when they were published.
 *
 * Publishing takes a page out of its workspace, so the `workspace_id` of a page never says what a workspace published.
 * Core's page versions say when a page was published, from a workspace or in the editor, and the publishing revisions
 * say what one workspace published.
 */
final class LivePages
{
    /** @return Builder<Page> the live pages that the signed-in person may see, whatever workspace is chosen */
    public static function visible(Site|int|null $site = null): Builder
    {
        $siteId = $site instanceof Site ? $site->id : $site;
        $page = new Page;

        return SiteAccess::current()->scope(Page::query()->withoutGlobalScopes())
            ->where($page->qualifyColumn('workspace_id'), 0)
            ->whereNull($page->qualifyColumn('deleted_at'))
            ->published()
            ->when($siteId !== null, static fn (Builder $pages): Builder => $pages->where($page->qualifyColumn('site_id'), $siteId));
    }

    /** @return Collection<int, array{page: Page, publishedAt: CarbonImmutable|null}> the last published first */
    public static function lastPublished(int $limit, ?Site $site = null): Collection
    {
        $user = auth()->user();

        if ($limit < 1 || ! $user instanceof User || ! $user->can('viewAny', Page::class)) {
            return new Collection;
        }

        $page = new Page;
        // This list names pages, and a page type can be limited to some roles.
        $listed = static fn (): Builder => self::visible($site)
            ->unless(SiteAccess::current()->isGlobal(), static fn (Builder $pages): Builder => $pages->accessibleByUser($user));

        // The latest of two moments: the last publish of its changes, and the day it first appeared. The first pages by
        // either moment hold the first pages by the latest of them.
        return self::withLastPublish($listed())->whereExists(self::publishes(...))
            ->latest('last_publish_at')->orderByDesc($page->qualifyColumn('id'))->limit($limit)->get()
            ->concat(self::withLastPublish($listed())
                ->orderByRaw('coalesce(visible_from, created_at) desc')->orderByDesc($page->qualifyColumn('id'))->limit($limit)->get())
            ->unique('id')
            ->map(static fn (Page $page): array => ['page' => $page, 'publishedAt' => self::publishedAt($page)])
            ->sortByDesc(static fn (array $entry): string => sprintf('%020d-%020d', $entry['publishedAt']?->getTimestamp() ?? 0, $entry['page']->id))
            ->take($limit)
            ->values();
    }

    /** How many pages were published between two moments, by a workspace or in the editor. */
    public static function countPublishedBetween(CarbonImmutable $start, CarbonImmutable $end, ?int $siteId = null): int
    {
        $page = new Page;

        return self::visible($siteId)
            ->where(static fn (Builder $published): Builder => $published
                ->whereBetween($page->qualifyColumn('visible_from'), [$start, $end])
                ->orWhere(static fn (Builder $undated): Builder => $undated
                    ->whereNull($page->qualifyColumn('visible_from'))
                    ->whereBetween($page->qualifyColumn('created_at'), [$start, $end]))
                ->orWhereExists(static function (QueryBuilder $publishes) use ($start, $end): void {
                    self::publishes($publishes);
                    $publishes->whereBetween('published_versions.occurred_at', [$start, $end]);
                }))
            ->count();
    }

    /**
     * @param  list<int>  $workspaceIds
     * @return array<int, int> how many pages each workspace published, by workspace
     */
    public static function countByWorkspace(array $workspaceIds): array
    {
        return PublishingRevision::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereIn('revisionable_type', self::pageTypes())
            ->toBase()
            ->selectRaw('workspace_id, count(distinct revisionable_id) as pages')
            ->groupBy('workspace_id')
            ->pluck('pages', 'workspace_id')
            ->mapWithKeys(static fn (mixed $pages, int|string $workspaceId): array => [(int) $workspaceId => is_numeric($pages) ? (int) $pages : 0])
            ->all();
    }

    /** @return list<string> the names under which a page is stored as the owner of a record */
    public static function pageTypes(): array
    {
        return array_values(array_unique([Page::class, (new Page)->getMorphClass()]));
    }

    /**
     * @param  Builder<Page>  $pages
     * @return Builder<Page>
     */
    private static function withLastPublish(Builder $pages): Builder
    {
        return $pages->with('site')
            ->select((new Page)->qualifyColumn('*'))
            ->selectSub(static function (QueryBuilder $publishes): void {
                self::publishes($publishes);
                $publishes->selectRaw('max(occurred_at)');
            }, 'last_publish_at');
    }

    private static function publishes(QueryBuilder $versions): void
    {
        $versions->from((new PageRevision)->getTable(), 'published_versions')
            ->whereColumn('published_versions.page_uuid', (new Page)->qualifyColumn('uuid'))
            ->where('published_versions.source', PageVersionSource::Publish->value);
    }

    private static function publishedAt(Page $page): ?CarbonImmutable
    {
        $lastPublish = $page->getAttribute('last_publish_at');
        $moments = array_filter([
            ($page->visible_from ?? $page->created_at)?->toImmutable(),
            is_string($lastPublish) ? CarbonImmutable::parse($lastPublish) : null,
        ]);

        return $moments === [] ? null : max($moments);
    }
}
