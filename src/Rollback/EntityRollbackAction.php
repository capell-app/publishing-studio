<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Rollback;

use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Events\VersionRolledBack;
use Capell\PublishingStudio\Exceptions\EntityNotInVersionException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\SwitchLiveCopy;
use Capell\PublishingStudio\Support\RecordTree;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Rolls back a single entity (identified by uuid) to the row that was live
 * at a target {@see Version}, leaving every other entity untouched.
 *
 * Strategy: locate the id in the target version's manifest whose row has
 * the requested uuid. Promote that row back to live (workspace_id=0,
 * un-soft-deleted), and delete any sibling rows at live with the same
 * uuid so there is exactly one live record for the entity.
 *
 * Intentionally narrow — bundled-level rollback lives in
 * {@see Rollback}. Callers that need a bundle
 * rollback should use that class instead.
 */
class EntityRollbackAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function handle(
        string $modelClass,
        string $entityUuid,
        Version $targetVersion,
        ?Authenticatable $actor = null,
        ?string $reason = null,
    ): EntityRollbackReport {
        if ($targetVersion->published_at === null) {
            throw new LogicException(sprintf(
                'Version #%d cannot be used as a rollback target: it was never published.',
                $targetVersion->id,
            ));
        }

        $targetIds = $targetVersion->manifestIdsFor($modelClass);
        if ($targetIds === []) {
            throw EntityNotInVersionException::missing($modelClass, $entityUuid, $targetVersion->id);
        }

        $targetRow = $modelClass::query()
            ->withoutGlobalScopes()
            ->whereIn((new $modelClass)->getKeyName(), $targetIds)
            ->where('uuid', $entityUuid)
            ->first();

        if (! $targetRow instanceof Model) {
            throw EntityNotInVersionException::missing($modelClass, $entityUuid, $targetVersion->id);
        }

        $locks = RecordLocks::forCopies($modelClass, $entityUuid);

        $report = DB::transaction(function () use ($locks, $modelClass, $entityUuid, $targetRow, $targetVersion, $actor, $reason): EntityRollbackReport {
            RecordTree::waitForTurn($modelClass);
            // As a publish does, so the two wait for each other, and nobody saves items on the copy that is about to go.
            Version::query()->where('is_live', true)->lockForUpdate()->value('id');
            $locks->take();
            $targetRow->refresh();

            $prototype = new $modelClass;
            $keyName = $prototype->getKeyName();
            $usesSoftDeletes = $this->usesSoftDeletes($prototype);

            $currentLive = $modelClass::query()
                ->withoutGlobalScopes()
                ->where('workspace_id', 0)
                ->where('uuid', $entityUuid)
                ->where($keyName, '!=', $targetRow->getKey())
                // Earlier releases left deleted copies, which are not the one to replace.
                ->when($usesSoftDeletes, static fn (Builder $query): Builder => $query->orderByRaw('case when deleted_at is null then 0 else 1 end'))
                ->orderByDesc($keyName)
                ->first();

            if ($targetRow->getAttribute('workspace_id') === 0
                && ($usesSoftDeletes ? $targetRow->getAttribute('deleted_at') : null) === null
                && ! $currentLive instanceof Model) {
                return new EntityRollbackReport(
                    modelClass: $modelClass,
                    entityUuid: $entityUuid,
                    targetVersionId: $targetVersion->id,
                    restoredId: (int) $targetRow->getKey(),
                    noOp: true,
                );
            }

            $beforePayload = $currentLive instanceof Model
                ? RecordPublishingRevisionAction::payloadFor($currentLive)
                : null;

            if ($currentLive instanceof Model) {
                $switch = new SwitchLiveCopy;
                $switch->restore($targetRow, [$currentLive], $targetVersion);
                $switch->finish();

                if ($usesSoftDeletes) {
                    $modelClass::query()
                        ->withoutGlobalScopes()
                        ->whereKey($currentLive->getKey())
                        ->forceDelete();
                } else {
                    $modelClass::query()
                        ->withoutGlobalScopes()
                        ->whereKey($currentLive->getKey())
                        ->delete();
                }
            }

            $targetRow->forceFill([
                'workspace_id' => 0,
                'shadowed_by_workspace_id' => 0,
            ]);

            if ($usesSoftDeletes && $targetRow->getAttribute('deleted_at') !== null) {
                $targetRow->setAttribute('deleted_at', null);
            }

            $targetRow->save();

            RecordPublishingRevisionAction::run(
                revisionableType: $modelClass,
                revisionableId: (int) $targetRow->getKey(),
                revisionableUuid: $entityUuid,
                eventType: PublishingRevisionEventEnum::Restored,
                beforePayload: $beforePayload,
                afterPayload: RecordPublishingRevisionAction::payloadFor($targetRow),
                version: $targetVersion,
                actor: $actor,
                notes: $reason,
            );

            return new EntityRollbackReport(
                modelClass: $modelClass,
                entityUuid: $entityUuid,
                targetVersionId: $targetVersion->id,
                restoredId: (int) $targetRow->getKey(),
                replacedId: $currentLive?->getKey() === null ? null : (int) $currentLive->getKey(),
            );
        });

        if (! $report->noOp) {
            event(new VersionRolledBack(
                version: $targetVersion,
                rolledBackTo: $targetVersion,
                actor: $actor,
                reason: $reason,
            ));
        }

        return $report;
    }

    private function usesSoftDeletes(Model $record): bool
    {
        $traitNames = array_map(
            static fn (string $fqcn): string => ltrim($fqcn, '\\'),
            class_uses_recursive($record),
        );

        return in_array(SoftDeletes::class, $traitNames, true);
    }
}
