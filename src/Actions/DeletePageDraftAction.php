<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Delete a single workspace-scoped draft row.
 *
 * The draft's own translations and web addresses are discarded with it, and
 * the live ones they replaced are released.
 *
 * When the owning workspace has no remaining draft rows after the delete,
 * every live row still shadowed by that workspace is un-shadowed so it
 * reappears in workspace context. If the workspace is a
 * {@see WorkspaceKindEnum::SinglePageDraft} and is now empty, it is deleted
 * too — those publishing-studio exist solely to host a single page draft.
 */
class DeletePageDraftAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $draft): void
    {
        if ((int) $draft->getAttribute('workspace_id') === 0) {
            throw new LogicException(sprintf(
                'DeletePageDraftAction expected a workspace draft row; got live row id=%s.',
                (string) $draft->getKey(),
            ));
        }

        $locks = RecordLocks::forCopies($draft::class, (string) $draft->uuid);

        DB::transaction(function () use ($draft, $locks): void {
            $locks->take();
            $this->delete($draft);
        });
    }

    private function delete(Page $draft): void
    {
        $workspace = $draft->getAttribute('workspace');

        Page::query()->withoutGlobalScopes()
            ->where('id', $draft->getKey())
            ->forceDelete();

        if (! $workspace instanceof Workspace) {
            return;
        }

        $this->discardPageRows($draft, $workspace);
        new MoveRecordReferences()->discardCopied($draft);
        new WorkspaceForkRevisions()->forgetContent($workspace->id, (string) $draft->uuid);

        if ($this->workspaceIsEmpty($workspace)) {
            $this->clearShadowsOwnedByWorkspace($workspace);

            if ($workspace->kind === WorkspaceKindEnum::SinglePageDraft) {
                $workspace->delete();
            }
        }
    }

    /**
     * The draft's translations and web addresses go with it, whether they hang
     * off the draft or off the live page, and the live ones they replaced are
     * released for other drafts.
     */
    private function discardPageRows(Page $draft, Workspace $workspace): void
    {
        $pageIds = Page::query()->withoutGlobalScopes()
            ->where('uuid', $draft->uuid)
            ->where('workspace_id', 0)
            ->pluck('id')
            ->push($draft->getKey())
            ->all();

        foreach ([[Translation::class, 'translatable_type', 'translatable_id'], [PageUrl::class, 'pageable_type', 'pageable_id']] as [$modelClass, $typeColumn, $idColumn]) {
            $table = (new $modelClass)->getTable();
            $rows = DB::table($table)
                ->where($typeColumn, $draft->getMorphClass())
                ->whereIn($idColumn, $pageIds);

            (clone $rows)->where('workspace_id', $workspace->id)->delete();
            (clone $rows)
                ->where('workspace_id', 0)
                ->where('shadowed_by_workspace_id', $workspace->id)
                ->update(['shadowed_by_workspace_id' => 0]);
        }
    }

    private function workspaceIsEmpty(Workspace $workspace): bool
    {
        return Page::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->doesntExist();
    }

    private function clearShadowsOwnedByWorkspace(Workspace $workspace): void
    {
        $shadowedLiveRows = Page::query()->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->where('shadowed_by_workspace_id', $workspace->id)
            ->get();

        $copyOnWrite = new CopyOnWriteAction;

        foreach ($shadowedLiveRows as $shadowedLive) {
            $copyOnWrite->clearShadow($shadowedLive, $workspace);
        }
    }
}
