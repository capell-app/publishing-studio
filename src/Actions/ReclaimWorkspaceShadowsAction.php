<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Marks the live rows a restored workspace has drafts of, as they were before it was deleted, see
 * {@see ReleaseWorkspaceShadowsAction}. Without the mark its preview shows a page twice. A row that another workspace
 * has taken since stays with that one.
 */
final class ReclaimWorkspaceShadowsAction
{
    use AsFake;
    use AsObject;

    public function handle(Workspace $workspace): void
    {
        foreach (array_keys(WorkspaceRegistry::all()) as $modelClass) {
            /** @var Model $prototype */
            $prototype = new $modelClass;
            $table = $prototype->getTable();

            if (! Schema::hasColumns($table, ['uuid', 'shadowed_by_workspace_id'])) {
                continue;
            }

            DB::table($table)
                ->where('workspace_id', 0)
                ->where('shadowed_by_workspace_id', 0)
                ->whereIn('uuid', DB::table($table)->where('workspace_id', $workspace->id)->whereNotNull('uuid')->pluck('uuid'))
                ->update(['shadowed_by_workspace_id' => $workspace->id]);
        }

        $this->reclaimWordsAndAddresses($workspace);
    }

    /**
     * The words and addresses of a page have no uuid, so they are found by their page and language. Only those the draft
     * has its own row for are marked: publishing takes a marked row without one off the live page. Left unmarked, a
     * preview finds the live address, which leads to a live page it hides, and the next save copies that address in again.
     */
    private function reclaimWordsAndAddresses(Workspace $workspace): void
    {
        $morphClass = (new Page)->getMorphClass();
        $copies = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereNotNull('uuid')->pluck('uuid', 'id');

        foreach ($copies as $copyId => $uuid) {
            $pageIds = Page::query()->withoutGlobalScopes()->where('uuid', $uuid)->where('workspace_id', 0)->whereNull('deleted_at')->pluck('id')->all();

            foreach ([[Translation::class, 'translatable', ['language_id']], [PageUrl::class, 'pageable', ['language_id', 'site_id', 'type']]] as [$modelClass, $owner, $sameColumns]) {
                $table = (new $modelClass)->getTable();
                $drafts = DB::table($table)
                    ->where($owner . '_type', $morphClass)
                    ->whereIn($owner . '_id', [$copyId, ...$pageIds])
                    ->where('workspace_id', $workspace->id)
                    ->get();

                foreach ($drafts as $draft) {
                    DB::table($table)
                        ->where($owner . '_type', $morphClass)
                        ->whereIn($owner . '_id', $pageIds)
                        ->where('workspace_id', 0)
                        ->where('shadowed_by_workspace_id', 0)
                        ->whereNull('deleted_at')
                        ->where(static function (Builder $query) use ($draft, $sameColumns): void {
                            foreach ($sameColumns as $column) {
                                $query->where($column, $draft->{$column});
                            }
                        })
                        // A page has one address of its own in a language, and any number of redirects.
                        ->when(($draft->type ?? null) !== null, static fn (Builder $query): Builder => $query->where('url', $draft->url))
                        ->update(['shadowed_by_workspace_id' => $workspace->id]);
                }
            }
        }
    }
}
