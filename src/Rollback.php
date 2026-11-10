<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\InvalidatePublishedWorkspaceFrontendCacheAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Events\VersionRolledBack;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Perform-builder an emergency rollback: promotes a previously-published
 * {@see Version} back to live. Intended for incident response when a
 * recent publish broke production.
 *
 * Steps, inside a single DB transaction with a row-level lock on the
 * live versions row:
 *
 *   1. Assert the target is a real, published, non-live version.
 *   2. Re-lock the current live id and bail if it has shifted since the
 *      target was inspected (prevents two simultaneous rollbacks).
 *   3. For every registered draftable, delete the live rows that publishes
 *      after the target put live and the target does not contain (soft
 *      delete where supported, so a roll-forward can restore them). Rows
 *      created directly on live are not part of any release and are kept.
 *   4. Restore (undelete) rows referenced by the target manifest that
 *      were soft-deleted by later publishes.
 *   5. Flip `is_live` on versions so the target is live again and the
 *      formerly-live version is demoted.
 *   6. Persist a new audit-trail Version row referencing the target via
 *      `rollback_of_version_id`.
 *   7. Dispatch {@see VersionRolledBack} and clear the public page cache
 *      for every page whose rows changed, outside the transaction.
 */
final readonly class Rollback
{
    public function __construct(private WorkspaceRegistry $registry = new WorkspaceRegistry) {}

    public function rollbackTo(
        Version $target,
        ?Authenticatable $actor = null,
        ?string $reason = null,
    ): Version {
        if ($target->published_at === null) {
            throw new LogicException(sprintf(
                'Version #%d cannot be used as a rollback target: it was never published.',
                $target->id,
            ));
        }

        $target->refresh();

        if ($target->is_live) {
            throw new LogicException(sprintf(
                'Version #%d is already live — rollback is a no-op.',
                $target->id,
            ));
        }

        $this->assertManifestIsSafeToRollback($target);

        $previousLiveSnapshot = Version::currentLive();
        $previousLiveId = $previousLiveSnapshot?->id;

        $result = DB::transaction(function () use ($target, $actor, $reason, $previousLiveId): array {
            $lockedLiveId = $this->lockCurrentLiveVersionId();

            throw_if($lockedLiveId !== $previousLiveId, StaleWorkspaceException::class, null, $lockedLiveId ?? 0);

            $previousLive = $lockedLiveId === null
                ? null
                : Version::query()->whereKey($lockedLiveId)->first();

            $pendingRevisions = [];
            $changedModelIds = [];

            foreach ($this->registry::all() as $modelClass => $registeredDraftable) {
                unset($registeredDraftable);

                $modelInstance = new $modelClass;
                $keyName = $modelInstance->getKeyName();
                $targetIds = $target->manifestIdsFor($modelClass);

                if ($targetIds !== []) {
                    $targetRows = $modelClass::query()
                        ->withoutGlobalScopes()
                        ->whereIn($keyName, $targetIds)
                        ->get();

                    foreach ($targetRows as $targetRow) {
                        $revisionableUuid = $this->revisionableUuidFor($targetRow);
                        $recordUuid = RecordUuidResolver::resolve($targetRow);
                        $currentLive = $recordUuid === null
                            ? null
                            : $this->findCurrentLive($modelClass, $recordUuid);

                        $this->reconcileRestoredPageRelations($targetRow, $currentLive, $target);

                        $pendingRevisions[] = [
                            'revisionable_type' => $modelClass,
                            'revisionable_id' => (int) $targetRow->getKey(),
                            'revisionable_uuid' => $revisionableUuid,
                            'before_payload' => $currentLive instanceof Model
                                ? RecordPublishingRevisionAction::payloadFor($currentLive)
                                : null,
                        ];
                    }
                }

                // Only undo rows that later publishes put live. Rows created
                // directly on live (uploads, saves with no workspace) are not
                // part of any release and are left alone. Deletion is soft
                // where the model allows it, so rolling forward can restore it.
                $undoneIds = $this->idsPublishedAfter($target, $modelClass, $targetIds);

                if ($undoneIds !== []) {
                    $deleteQuery = $modelClass::query()
                        ->withoutGlobalScopes()
                        ->where('workspace_id', 0)
                        ->whereIn($keyName, $undoneIds);

                    if ($this->usesSoftDeletes($modelInstance)) {
                        $deleteQuery->whereNull('deleted_at')->update(['deleted_at' => now()]);
                    } else {
                        $deleteQuery->delete();
                    }

                    $changedModelIds[$modelClass] = [...$changedModelIds[$modelClass] ?? [], ...$undoneIds];
                }

                $changedModelIds[$modelClass] = [...$changedModelIds[$modelClass] ?? [], ...array_map(intval(...), $targetIds)];

                // Old releases may predate publish-time claim cleanup. A snapshot
                // retains workspace rows, so its claims must remain exclusive.
                $owners = $modelClass::query()->withoutGlobalScopes()
                    ->whereIn($keyName, $targetIds)
                    ->where('workspace_id', 0)
                    ->pluck('shadowed_by_workspace_id')->unique();
                foreach ($owners as $ownerId) {
                    $owner = Workspace::query()->whereKey($ownerId)->first();
                    if ($owner?->status !== WorkspaceStatusEnum::Published) {
                        continue;
                    }

                    $hasDrafts = array_any(array_keys($this->registry::all()), static fn (string $draftableClass): bool => $draftableClass::query()->withoutGlobalScopes()->where('workspace_id', $ownerId)->exists());

                    if (! $hasDrafts) {
                        $modelClass::query()->withoutGlobalScopes()
                            ->whereIn($keyName, $targetIds)->where('workspace_id', 0)
                            ->where('shadowed_by_workspace_id', $ownerId)
                            ->update(['shadowed_by_workspace_id' => 0]);
                    }
                }

                if ($targetIds !== [] && $this->usesSoftDeletes($modelInstance)) {
                    $modelClass::query()
                        ->withoutGlobalScopes()
                        ->where('workspace_id', 0)
                        ->whereIn($keyName, $targetIds)
                        ->whereNotNull('deleted_at')
                        ->update(['deleted_at' => null]);
                }
            }

            if ($previousLive instanceof Version) {
                $previousLive->is_live = false;
                $previousLive->save();
            }

            $target->is_live = true;
            $target->save();

            $rollbackRecord = Version::query()->create([
                'uuid' => (string) Str::uuid(),
                'number' => (int) (Version::query()->max('number') ?? 0) + 1,
                'name' => 'Rollback to ' . ($target->name ?? ('#' . $target->id)),
                'notes' => $reason,
                'is_live' => false,
                'manifest' => $target->manifest,
                'source_workspace_id' => null,
                'rollback_of_version_id' => $target->id,
                'published_by_type' => $actor?->getMorphClass(),
                'published_by_id' => $actor?->getKey(),
                'published_at' => now(),
            ]);

            foreach ($pendingRevisions as $pendingRevision) {
                $revisionableType = $pendingRevision['revisionable_type'];
                $restoredRow = $revisionableType::query()
                    ->withoutGlobalScopes()
                    ->whereKey($pendingRevision['revisionable_id'])
                    ->first();

                RecordPublishingRevisionAction::run(
                    revisionableType: $pendingRevision['revisionable_type'],
                    revisionableId: $pendingRevision['revisionable_id'],
                    revisionableUuid: $pendingRevision['revisionable_uuid'],
                    eventType: PublishingRevisionEventEnum::Restored,
                    beforePayload: $pendingRevision['before_payload'],
                    afterPayload: $restoredRow instanceof Model
                        ? RecordPublishingRevisionAction::payloadFor($restoredRow)
                        : null,
                    version: $rollbackRecord,
                    actor: $actor,
                    notes: $reason,
                );
            }

            return [$rollbackRecord, $previousLive, $changedModelIds];
        });

        [$rollbackRecord, $previousLive, $changedModelIds] = $result;

        InvalidatePublishedWorkspaceFrontendCacheAction::run($changedModelIds);

        event(new VersionRolledBack(
            version: $rollbackRecord,
            rolledBackTo: $target,
            previousLiveVersion: $previousLive,
            actor: $actor,
            reason: $reason,
        ));

        return $rollbackRecord;
    }

    /**
     * Ids of rows a publish after the target put live, excluding the
     * target's own rows. Read from the publish revisions each release
     * records, so rows that never went through a release are never chosen.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return list<int>
     */
    private function idsPublishedAfter(Version $target, string $modelClass, array $targetIds): array
    {
        $laterVersionIds = Version::query()
            ->where('number', '>', $target->number)
            ->whereNull('rollback_of_version_id')
            ->pluck('id');

        if ($laterVersionIds->isEmpty()) {
            return [];
        }

        $query = PublishingRevision::query()
            ->where('revisionable_type', $modelClass)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereIn('version_id', $laterVersionIds);

        if ($targetIds !== []) {
            $query->whereNotIn('revisionable_id', $targetIds);
        }

        return array_values(array_unique(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $query->pluck('revisionable_id')->all(),
        )));
    }

    private function lockCurrentLiveVersionId(): ?int
    {
        $query = Version::query()->where('is_live', true)->lockForUpdate();

        $id = $query->value('id');

        return $id === null ? null : (int) $id;
    }

    private function usesSoftDeletes(Model $record): bool
    {
        $traitNames = array_map(
            static fn (string $fqcn): string => ltrim($fqcn, '\\'),
            class_uses_recursive($record),
        );

        return in_array(SoftDeletes::class, $traitNames, true);
    }

    private function assertManifestIsSafeToRollback(Version $target): void
    {
        $manifest = $target->manifest;

        if ($manifest === []) {
            throw new LogicException(sprintf(
                'Version #%d cannot be used as a rollback target: it has an empty manifest.',
                $target->id,
            ));
        }

        $registeredModelClasses = array_keys($this->registry::all());
        $missingModelClasses = array_values(array_diff($registeredModelClasses, array_keys($manifest)));

        if ($missingModelClasses !== []) {
            throw new LogicException(sprintf(
                'Version #%d cannot be used as a rollback target: it is missing manifest entries for %s.',
                $target->id,
                implode(', ', $missingModelClasses),
            ));
        }
    }

    private function revisionableUuidFor(Model $record): ?string
    {
        $uuid = RecordUuidResolver::resolve($record);

        if ($uuid !== null) {
            return $uuid;
        }

        $key = $record->getKey();

        return $key === null ? null : (string) $key;
    }

    private function reconcileRestoredPageRelations(Model $targetRow, ?Model $currentLive, Version $targetVersion): void
    {
        if (! $targetRow instanceof Page || ! $currentLive instanceof Page) {
            return;
        }

        $targetId = $targetRow->getKey();
        $currentLiveId = $currentLive->getKey();

        if (! is_int($targetId) || ! is_int($currentLiveId) || $targetId === $currentLiveId) {
            return;
        }

        PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $targetRow->getMorphClass())
            ->where('pageable_id', $currentLiveId)
            ->where('workspace_id', 0)
            ->update(['pageable_id' => $targetId]);

        // Only inherited target translations need relinking. Newer covered-language
        // rows must not collide with the historical translations restored below.
        Translation::query()
            ->withoutGlobalScopes()
            ->whereIn((new Translation)->getKeyName(), $targetVersion->manifestIdsFor(Translation::class))
            ->where('translatable_type', $targetRow->getMorphClass())
            ->where('translatable_id', $currentLiveId)
            ->where('workspace_id', 0)
            ->update(['translatable_id' => $targetId]);
    }

    /** @param class-string<Model> $modelClass */
    private function findCurrentLive(string $modelClass, string $recordUuid): ?Model
    {
        $model = new $modelClass;
        $query = $modelClass::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->where('uuid', $recordUuid);

        if ($this->usesSoftDeletes($model)) {
            $deletedAtColumn = defined($model::class . '::DELETED_AT')
                ? constant($model::class . '::DELETED_AT')
                : 'deleted_at';

            if (! is_string($deletedAtColumn)) {
                throw new LogicException(sprintf('%s must define a string DELETED_AT column.', $model::class));
            }

            $query->whereNull($deletedAtColumn);
        }

        return $query->first();
    }
}
