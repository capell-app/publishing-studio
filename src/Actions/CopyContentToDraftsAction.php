<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\IndistinguishableRecordsException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives the drafts of a restored workspace a copy of the live content again, such as the items on a page. Deleting the
 * workspace removed the ones they had, see {@see DiscardDraftContentAction}.
 */
final class CopyContentToDraftsAction
{
    use AsFake;
    use AsObject;

    public function handle(Workspace $workspace): void
    {
        // Deleting it left its drafts alone.
        if ($workspace->status === WorkspaceStatusEnum::Published) {
            return;
        }

        $locks = RecordLocks::forWorkspace($workspace);

        DB::transaction(static function () use ($workspace, $locks): void {
            $locks->take();

            foreach (WorkspaceRegistry::all() as $modelClass => $registered) {
                if (! ($registered->rule->replacesLive ?? false) || UpdateLiveRow::handles($modelClass)) {
                    continue;
                }

                foreach ($modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get() as $draft) {
                    self::copyTo($draft, $workspace);
                }
            }
        });
    }

    private static function copyTo(Model $draft, Workspace $workspace): void
    {
        $uuid = RecordUuidResolver::resolve($draft);
        $forks = new WorkspaceForkRevisions;

        // One with notes was deleted by an older version, which left it everything it had.
        if ($uuid === null || ($draft->getAttributes()['deleted_at'] ?? null) !== null || $forks->contentNotes($workspace->id, $uuid) !== []) {
            return;
        }

        try {
            $live = new RecordIdentity()->replacedBy($draft);
        } catch (IndistinguishableRecordsException) {
            // Publishing says so, and until then the live content stays where it is.
            return;
        }

        if ($live instanceof Model && ($live->getAttributes()['deleted_at'] ?? null) === null) {
            $forks->recordContent($workspace->id, $uuid, new MoveRecordReferences()->copyToDraft($live, $draft));
        }
    }
}
