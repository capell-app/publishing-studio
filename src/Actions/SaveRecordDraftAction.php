<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Data\SavedRecordDraftData;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\Support\DraftContent;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;
use UnexpectedValueException;

/** @method static SavedRecordDraftData run(Model $record, array<string, mixed> $data, AuthenticatedUser $user, ?Workspace $workspace = null, ?callable $saveRelationships = null) */
final class SaveRecordDraftAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(
        Model $record,
        array $data,
        AuthenticatedUser $user,
        ?Workspace $workspace = null,
        ?callable $saveRelationships = null,
    ): SavedRecordDraftData {
        $ownWorkspace = null;

        if (! $workspace instanceof Workspace) {
            $workspace = $ownWorkspace = CreateRecordDraftWorkspaceAction::run($record, $user);
        }

        $forkedFromLive = (int) $record->getAttribute('workspace_id') === 0;

        // A new draft takes a place in the tree, and so does one that moves.
        $takesPlace = $forkedFromLive || (array_key_exists('parent_id', $data) && RecordKeys::int($data['parent_id']) !== RecordKeys::int($record->getRawOriginal('parent_id')));

        $save = function () use ($record, $data, $workspace, $saveRelationships, $forkedFromLive, $takesPlace): Model {
            if ($takesPlace) {
                RecordTree::waitForTurn($record::class);
            }

            RecordLocks::holdForDraft($record);

            if ($forkedFromLive) {
                RecordTree::takeOverParent($record);
            }

            $draft = $this->resolveDraft($record, $workspace);
            $draft->fill($data);
            $draft->save();

            // Record the live row's state at fork time so publishing can detect
            // live edits made afterwards. The first fork wins, so re-saving an
            // existing draft keeps the original baseline.
            if ($forkedFromLive) {
                new WorkspaceForkRevisions()->recordFork($record, $workspace, $draft);

                if ($draft->wasRecentlyCreated) {
                    new DraftContent()->start($record, $draft, $workspace, array_key_exists('parent_id', $data) ? $data['parent_id'] : $record->getAttributes()['parent_id'] ?? null);
                }
            }

            if ($saveRelationships !== null) {
                $saveRelationships($draft, $workspace);
            }

            if ($forkedFromLive) {
                DB::table($record->getTable())
                    ->where($record->getKeyName(), $record->getKey())
                    ->where('workspace_id', 0)
                    ->update(['shadowed_by_workspace_id' => $workspace->id]);
            }

            return $draft;
        };

        try {
            $draft = RecordInUseException::unlessBusy(static fn (): Model => DB::transaction($save));
        } catch (Throwable $throwable) {
            // Nothing is in it, and nobody asked for an empty workspace.
            $ownWorkspace?->forceDelete();

            throw $throwable;
        }

        $userId = $user->getKey();

        if (! is_int($userId)) {
            throw new UnexpectedValueException('Publishing workspace authors must have an integer key.');
        }

        $workspace->updated_by = $userId;
        $workspace->save();

        return new SavedRecordDraftData($draft, $workspace);
    }

    private function resolveDraft(Model $record, Workspace $workspace): Model
    {
        if ((int) $record->getAttribute('workspace_id') === $workspace->id) {
            return $record;
        }

        $uuid = RecordUuidResolver::resolve($record);

        if ($uuid !== null) {
            $existing = $record::query()
                ->withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)
                ->where('uuid', $uuid)
                ->first();

            if ($existing instanceof Model) {
                return $existing;
            }
        }

        // The caller fills the requested changes before the first save. Persisting
        // an unchanged clone can collide with the live record's unique identity.
        return WorkspaceRegistry::get($record::class)->cloneInto($record, $workspace);
    }
}
