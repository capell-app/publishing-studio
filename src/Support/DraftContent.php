<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordReferences;
use Capell\PublishingStudio\References\ReferenceKind;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Gives a new draft what copying its row leaves behind: its parent, and its own copy of the content it starts with. */
final readonly class DraftContent
{
    /** @param  mixed  $parentId  where the author wants it, which is the live parent unless they chose another */
    public function start(Model $live, Model $draft, Workspace $workspace, mixed $parentId): void
    {
        new RecordTree()->file($draft, $parentId);

        $uuid = RecordUuidResolver::resolve($live);

        if ($uuid !== null) {
            new WorkspaceForkRevisions()->recordContent($workspace->id, $uuid, new MoveRecordReferences()->copyToDraft($live, $draft));
        }
    }

    /**
     * Notes a live picture that was removed or replaced while making a draft of the page it is on. The draft has no copy of
     * it to delete, and a second row to say so would need the same unique uuid. Publishing leaves it with the old copy.
     */
    public function noteRemovedPicture(Model $picture, Workspace $workspace): bool
    {
        $owner = $picture instanceof Media ? $picture->model()->withoutGlobalScopes()->first() : null;
        $uuid = $owner instanceof Model ? RecordUuidResolver::resolve($owner) : null;

        if ($uuid === null || ! (WorkspaceRegistry::all()[$owner::class] ?? null)?->rule?->replacesLive) {
            return false;
        }

        new WorkspaceForkRevisions()->recordContent($workspace->id, $uuid, ['media.model_id' => [RecordKeys::of($picture) => null]]);

        return true;
    }

    /**
     * Whether a picture is on a draft of this workspace already, or on something placed on one. It is then the draft's own
     * copy: nobody else sees it, so it is changed or removed itself. A picture's unique uuid leaves no room for another copy.
     */
    public function isPictureOfDraft(Model $picture, Workspace $workspace): bool
    {
        $owner = $picture instanceof Media ? $picture->model()->withoutGlobalScopes()->first() : null;

        if (! $owner instanceof Model) {
            return false;
        }

        if (isset(WorkspaceRegistry::all()[$owner::class])) {
            return RecordKeys::int($owner->getAttribute('workspace_id')) === $workspace->id;
        }

        foreach (RecordReferences::shared() as $reference) {
            if ($reference->kind !== ReferenceKind::Content || ! $reference->isCopiedToDraft || $reference->typeColumn === null || $reference->tableName() !== $owner->getTable()) {
                continue;
            }

            $type = $owner->getAttribute($reference->typeColumn);
            $recordClass = is_string($type) ? Relation::getMorphedModel($type) ?? $type : '';

            if (isset(WorkspaceRegistry::all()[$recordClass])
                && $recordClass::query()->withoutGlobalScopes()->whereKey($owner->getAttribute($reference->idColumn))->where('workspace_id', $workspace->id)->exists()) {
                return true;
            }
        }

        return false;
    }
}
