<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Review;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives a staged copy of a page its own full set of translations and web
 * addresses in the workspace, so its editor can open, save and publish them.
 *
 * Saving the live page's form inside a workspace forks only the rows that
 * changed, and the forks stay attached to the live page, where the copy's
 * editor cannot see them. This moves each fork onto the copy (a translation
 * fork replaces the copy's earlier translation in that language) and copies
 * every other live row the copy does not have yet. Each live row it copies is
 * marked as shadowed by the workspace, as copy-on-write does, unless another
 * workspace already shadows it. That mark records what the copy took from the
 * page: a later save does not copy a row in again after the copy removed it,
 * the copy's own address does not collide with it, and publishing removes a
 * live translation the copy removed but keeps one added to the page since.
 * These rows are not public until the workspace is published, so they are
 * written without model events.
 */
final class AnchorStagedPageContentAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $live, Page $copy, Workspace $workspace): void
    {
        DB::transaction(function () use ($live, $copy, $workspace): void {
            $table = (new Translation)->getTable();
            $workspaceId = $workspace->id;

            $forks = $this->translations($live, $workspaceId)->get()->keyBy('language_id');
            $anchored = $this->translations($copy, $workspaceId)->get()->keyBy('language_id');

            foreach ($forks as $languageId => $fork) {
                $replaced = $anchored->get($languageId);

                if ($replaced instanceof Translation) {
                    DB::table($table)->where('id', $replaced->getKey())->delete();
                }

                DB::table($table)->where('id', $fork->getKey())->update(['translatable_id' => $copy->getKey()]);
                $anchored->put($languageId, $fork);
            }

            // A live translation this workspace already shadows was taken into the
            // copy before; if the copy no longer has it, the copy removed it.
            $liveTranslations = $this->translations($live, 0)
                ->whereNull('deleted_at')
                ->where('shadowed_by_workspace_id', 0)
                ->get();

            foreach ($liveTranslations as $liveTranslation) {
                if ($anchored->has($liveTranslation->language_id)) {
                    continue;
                }

                $translation = $liveTranslation->replicate();
                $translation->setAttribute('translatable_id', $copy->getKey());
                $translation->setAttribute('workspace_id', $workspaceId);
                $translation->setAttribute('shadowed_by_workspace_id', 0);
                $translation->saveQuietly();

                new WorkspaceForkRevisions()->recordWords($liveTranslation, $workspace);
                $this->shadow($table, (int) $liveTranslation->id, $workspaceId);
            }

            $this->anchorUrls($live, $copy, $workspaceId);
        });
    }

    private function anchorUrls(Page $live, Page $copy, int $workspaceId): void
    {
        $table = (new PageUrl)->getTable();

        DB::table($table)
            ->where('pageable_type', $live->getMorphClass())
            ->where('pageable_id', $live->getKey())
            ->where('workspace_id', $workspaceId)
            ->update(['pageable_id' => $copy->getKey()]);

        // A live address already shadowed by this workspace has its fork, now on the copy.
        $liveUrls = PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $live->getMorphClass())
            ->where('pageable_id', $live->getKey())
            ->where('workspace_id', 0)
            ->where('shadowed_by_workspace_id', 0)
            ->whereNull('deleted_at')
            ->get();

        foreach ($liveUrls as $liveUrl) {
            // An address another workspace shadows stays unmarked, so it is met
            // again on every save: copy it only once.
            $alreadyCopied = PageUrl::query()
                ->withoutGlobalScopes()
                ->where('pageable_type', $copy->getMorphClass())
                ->where('pageable_id', $copy->getKey())
                ->where('workspace_id', $workspaceId)
                ->where('site_id', $liveUrl->site_id)
                ->where('language_id', $liveUrl->language_id)
                ->where('url', $liveUrl->url)
                ->exists();

            if (! $alreadyCopied) {
                $url = $liveUrl->replicate();
                $url->setAttribute('pageable_id', $copy->getKey());
                $url->setAttribute('workspace_id', $workspaceId);
                $url->setAttribute('shadowed_by_workspace_id', 0);
                $url->saveQuietly();
            }

            $this->shadow($table, (int) $liveUrl->id, $workspaceId);
        }
    }

    /** Marks a live row as shadowed by this workspace unless another one already does. */
    private function shadow(string $table, int $id, int $workspaceId): void
    {
        DB::table($table)
            ->where('id', $id)
            ->where('shadowed_by_workspace_id', 0)
            ->update(['shadowed_by_workspace_id' => $workspaceId]);
    }

    /** @return Builder<Translation> */
    private function translations(Page $page, int $workspaceId): Builder
    {
        return Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $page->getMorphClass())
            ->where('translatable_id', $page->getKey())
            ->where('workspace_id', $workspaceId);
    }
}
