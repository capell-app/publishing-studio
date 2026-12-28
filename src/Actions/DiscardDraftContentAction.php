<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\RecordReferences;
use Capell\PublishingStudio\References\ReferenceKind;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Removes what the drafts of a deleted, discarded or pruned workspace were given a copy of, such as the items on a page and
 * their pictures. Nobody can open those any more, and the files would stay for good.
 *
 * The notes about which live content the drafts had decided on go with them. Without that, a workspace that is restored and
 * published would take the live items off the page, because its draft no longer has them.
 */
final class DiscardDraftContentAction
{
    use AsFake;
    use AsObject;

    public function handle(Workspace $workspace): void
    {
        // What it published is live now, or belongs to a release that somebody can still roll back to.
        if ($workspace->status === WorkspaceStatusEnum::Published) {
            return;
        }

        $locks = RecordLocks::forWorkspace($workspace);

        DB::transaction(static function () use ($workspace, $locks): void {
            $locks->take();

            foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
                $isGivenCopies = array_any(RecordReferences::for($modelClass, ReferenceKind::Content), static fn (RecordReference $reference): bool => $reference->isCopiedToDraft);

                foreach ($isGivenCopies ? $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get() : [] as $draft) {
                    new MoveRecordReferences()->discardCopied($draft);
                    $uuid = RecordUuidResolver::resolve($draft);

                    if ($uuid !== null) {
                        new WorkspaceForkRevisions()->forgetContent($workspace->id, $uuid);
                    }
                }
            }
        });
    }
}
