<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidSchedulerMetadataException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Takes the pages a workspace published off the public site.
 *
 * Which pages those are is read from the revisions its publish recorded, and
 * never from the manifest of its version: a manifest lists every page that was
 * live at that moment, on every site.
 */
final class ExpireWorkspacePublicVisibilityAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<class-string, array<int, int>> the pages taken off the site
     *
     * @throws InvalidSchedulerMetadataException when nothing records what the workspace published, or a home page is among it
     */
    public function handle(Workspace $workspace, ?CarbonImmutable $expiredAt = null): array
    {
        $expiredAt ??= CarbonImmutable::now();

        $pageIds = DB::transaction(function () use ($workspace, $expiredAt): array {
            $status = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->first(['id', 'status'])?->status;
            $version = $workspace->publishedVersion()->latest('published_at')->latest('id')->first();

            if ($status !== WorkspaceStatusEnum::Published || ! $version instanceof Version) {
                return [];
            }

            $published = $this->pagesPublishedBy($workspace, $version);
            $pageIds = $published->reject(static fn (Page $page): bool => $page->trashed())->map(static fn (Page $page): int => $page->id)->values()->all();
            $homePageIds = Page::query()->withoutGlobalScopes()->whereIn('id', $published->modelKeys())->homePage()->get(['id'])
                ->map(static fn (Page $page): int => $page->id)->all();

            if (array_intersect($pageIds, $homePageIds) !== []) {
                throw new InvalidSchedulerMetadataException((string) __('capell-publishing-studio::scheduler.validation.homepage_unpublish_blocked'));
            }

            // Also on the rows that are deleted now: one that is restored, or brought back by a rollback, is past its end date too.
            Page::query()->withoutGlobalScopes()->whereIn('id', array_diff($published->modelKeys(), $homePageIds))->update(['visible_until' => $expiredAt]);

            return $pageIds;
        });

        if ($pageIds === []) {
            return [];
        }

        InvalidatePublishedWorkspaceFrontendCacheAction::run([Page::class => $pageIds]);
        // The end date is written without model events, so HTML Cache hears nothing of it and would go on serving its stored copy.
        ClearStoredPagesForPublishedRowsAction::run([Page::class => $pageIds], [Page::class => $pageIds]);

        return [Page::class => $pageIds];
    }

    /**
     * The rows this version put live. Every publish of a page puts a new row
     * live and deletes the one before it, and a rollback brings the older row
     * back. So a page that was published again since, or rolled back, is a
     * deleted row here, and the one that is live in its place is not in it.
     *
     * @return Collection<int, Page>
     */
    private function pagesPublishedBy(Workspace $workspace, Version $version): Collection
    {
        $publishedIds = $this->pageRevisions()
            ->where('workspace_id', $workspace->getKey())
            ->where('version_id', $version->getKey())
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->pluck('revisionable_id');

        if ($publishedIds->isEmpty()) {
            throw new InvalidSchedulerMetadataException((string) __('capell-publishing-studio::scheduler.validation.unpublish_pages_unknown'));
        }

        // Locked, so a publish of the same page either comes first and is seen, or waits.
        return Page::query()->withoutGlobalScopes()->whereIn('id', $publishedIds)->lockForUpdate()->get(['id', 'deleted_at']);
    }

    /** @return Builder<PublishingRevision> */
    private function pageRevisions(): Builder
    {
        $pageClasses = array_filter(array_keys(WorkspaceRegistry::all()), static fn (string $class): bool => is_a($class, Page::class, true));

        return PublishingRevision::query()->whereIn('revisionable_type', array_values(array_unique([Page::class, ...$pageClasses])));
    }
}
