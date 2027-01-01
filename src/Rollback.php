<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\PublishingStudio\Actions\ClearStoredPagesForPublishedRowsAction;
use Capell\PublishingStudio\Actions\InvalidatePublishedWorkspaceFrontendCacheAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Events\VersionRolledBack;
use Capell\PublishingStudio\Exceptions\RollbackRefusedException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\SwitchLiveCopy;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Capell\PublishingStudio\Support\OverwrittenRows;
use Capell\PublishingStudio\Support\PageWords;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordSites;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Perform-builder an emergency rollback: promotes a previously-published
 * {@see Version} back to live. Intended for incident response when a
 * recent publish broke production.
 *
 * Steps, inside a single DB transaction with a row-level lock on the
 * live versions row:
 *
 *   1. Assert the target is a real, published, non-live version, and that the
 *      release a person was asked about is still the live one.
 *   2. Re-lock the current live id and bail if it has shifted since the
 *      target was inspected (prevents two simultaneous rollbacks).
 *   3. For every registered draftable, delete the live rows that publishes
 *      after the target put live and the target does not contain (soft
 *      delete where supported, so a roll-forward can restore them). Rows
 *      created directly on live are not part of any release and are kept.
 *      A restored row takes back what refers to the record from the copy that
 *      was live ({@see SwitchLiveCopy}), and that copy leaves live.
 *   4. Restore (undelete) rows referenced by the target manifest that
 *      were soft-deleted by later publishes.
 *   5. Flip `is_live` on versions so the target is live again and the
 *      formerly-live version is demoted.
 *   6. Persist a new audit-trail Version row referencing the target via
 *      `rollback_of_version_id`.
 *      A person who may not roll back on every site that changed by then is
 *      refused, and nothing changes. Without an actor nobody is asked.
 *   7. Dispatch {@see VersionRolledBack} and clear the public page cache
 *      for every page whose rows changed, outside the transaction.
 */
final readonly class Rollback
{
    /** Words and addresses go by the name of the record these lead to. */
    private const array NAMED_BY = ['translatable', 'pageable'];

    public function __construct(private WorkspaceRegistry $registry = new WorkspaceRegistry) {}

    public function rollbackTo(
        Version $target,
        ?Authenticatable $actor = null,
        ?string $reason = null,
        ?int $liveWhenAsked = null,
    ): Version {
        if ($target->published_at === null) {
            throw new RollbackRefusedException(sprintf(
                'Version #%d cannot be used as a rollback target: it was never published.',
                $target->id,
            ), (string) __('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
        }

        $target->refresh();

        if ($target->is_live) {
            throw new RollbackRefusedException(sprintf(
                'Version #%d is already live — rollback is a no-op.',
                $target->id,
            ), (string) __('capell-publishing-studio::workspace.revisions.rollback_release_already_live'));
        }

        $this->assertManifestIsSafeToRollback($target);

        $previousLiveSnapshot = Version::currentLive();
        $previousLiveId = $previousLiveSnapshot?->id;

        // Whoever confirmed was told what would change then. A release that went live since is not part of that answer. 0 stands for no release.
        throw_if($liveWhenAsked !== null && $liveWhenAsked !== ($previousLiveId ?? 0), StaleWorkspaceException::class, null, $previousLiveId ?? 0);

        $locks = RecordLocks::forRollback($target);

        $result = DB::transaction(function () use ($target, $actor, $reason, $previousLiveId, $locks): array {
            if (array_any(WorkspaceRegistry::modelClasses(), static fn (string $modelClass): bool => RecordTree::isTree($modelClass) && $target->manifestIdsFor($modelClass) !== [])) {
                RecordTree::waitForTurn(Page::class);
            }

            $lockedLiveId = $this->lockCurrentLiveVersionId();

            throw_if($lockedLiveId !== $previousLiveId, StaleWorkspaceException::class, null, $lockedLiveId ?? 0);

            $locks->take();

            $previousLive = $lockedLiveId === null
                ? null
                : Version::query()->whereKey($lockedLiveId)->first();

            $pendingRevisions = [];
            $changedModelIds = [];
            $undoneModelIds = [];
            $broughtBackIds = [];
            $schema = new TableColumnCache;
            $changedSites = new RecordSites($schema);
            $identity = new RecordIdentity($schema);
            $switch = new SwitchLiveCopy($schema);

            foreach ($this->registry::all() as $modelClass => $registeredDraftable) {
                $modelInstance = new $modelClass;
                $keyName = $modelInstance->getKeyName();
                $targetIds = $target->manifestIdsFor($modelClass);
                $replacedIds = [];

                if ($targetIds !== []) {
                    $overwritten = match (true) {
                        UpdateLiveRow::handles($modelClass) => new UpdateLiveRow($schema)->restore($target, $modelClass, $targetIds),
                        $registeredDraftable->naturalKey === [] => [],
                        default => new OverwrittenRows($schema)->bringBack($target, $modelClass, $registeredDraftable->naturalKey, $targetIds, $switch),
                    };
                    // What is replaced in place may have been on another site until now.
                    $changedSites->addRows(array_map(static fn (array $before): Model => (new $modelClass)->setRawAttributes($before), array_filter($overwritten)));
                    $targetRows = $modelClass::query()
                        ->withoutGlobalScopes()
                        ->whereIn($keyName, $targetIds)
                        ->get();

                    foreach ($targetRows as $targetRow) {
                        $revisionableUuid = $this->revisionableUuidFor($targetRow);
                        $otherLive = array_values(array_filter(
                            $identity->otherLiveVersions($targetRow),
                            static fn (Model $live): bool => ! in_array(RecordKeys::of($live), $targetIds, true),
                        ));
                        $isRemoved = ($targetRow->getAttributes()['deleted_at'] ?? null) !== null;
                        $isLive = RecordUuidResolver::resolve($targetRow) !== null && ! $isRemoved;
                        $currentLive = $otherLive[0] ?? ($isLive ? $targetRow : null);

                        if ($otherLive !== [] || $isRemoved || array_key_exists(RecordKeys::of($targetRow), $overwritten)) {
                            $broughtBackIds[$modelClass][] = RecordKeys::of($targetRow);
                        }

                        if ($otherLive !== []) {
                            $switch->restore($targetRow, $otherLive, $target);
                            $registeredDraftable->finalizeOnPublish($targetRow);
                            $replacedIds = [...$replacedIds, ...array_map(RecordKeys::of(...), $otherLive)];
                        }

                        $pendingRevisions[] = [
                            'revisionable_type' => $modelClass,
                            'revisionable_id' => (int) $targetRow->getKey(),
                            'revisionable_uuid' => $revisionableUuid,
                            'before_payload' => $overwritten[RecordKeys::of($targetRow)] ?? ($currentLive instanceof Model
                                ? RecordPublishingRevisionAction::payloadFor($currentLive)
                                : null),
                        ];
                    }
                }

                // Only undo rows that later publishes put live. Rows created
                // directly on live (uploads, saves with no workspace) are not
                // part of any release and are left alone. Deletion is soft
                // where the model allows it, so rolling forward can restore it.
                // A copy the target replaces goes too, whichever release put it live.
                $undoneIds = array_values(array_unique([...$this->idsPublishedAfter($target, $modelClass, $targetIds), ...$this->idsRemovedBy($target, $modelClass, $targetIds), ...$replacedIds]));

                // Asked before the rows go, because one that is deleted outright no longer says whose it was.
                $changedSites->add($modelClass, [...$broughtBackIds[$modelClass] ?? [], ...$this->stillLive($modelClass, $undoneIds)]);

                if ($undoneIds !== []) {
                    $deleteQuery = $modelClass::query()
                        ->withoutGlobalScopes()
                        ->where('workspace_id', 0)
                        ->whereIn($keyName, $undoneIds);

                    if ($modelClass === PageUrl::class) {
                        new PageWords()->takeOffLive($undoneIds);
                    } elseif ($this->usesSoftDeletes($modelInstance)) {
                        $deleteQuery->whereNull('deleted_at')->update(['deleted_at' => now()]);
                    } else {
                        $deleteQuery->delete();
                    }

                    $changedModelIds[$modelClass] = [...$changedModelIds[$modelClass] ?? [], ...$undoneIds];
                    $undoneModelIds[$modelClass] = $undoneIds;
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

            throw_if(
                $actor instanceof Authenticatable && ! WorkspaceAccess::actorMayRollBackOn($actor, static fn (): RecordSites => $changedSites),
                AuthorizationException::class,
                (string) __('capell-publishing-studio::workspace.revisions.rollback_release_sites_forbidden'),
            );

            $content = $switch->finish();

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
                'manifest' => [...array_diff_key($target->manifest, [Version::BROUGHT_WITH_DRAFT => true, Version::CONTENT_LEFT => true]), ...$content],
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

            return [$rollbackRecord, $previousLive, $changedModelIds, $undoneModelIds, $broughtBackIds];
        });

        [$rollbackRecord, $previousLive, $changedModelIds, $undoneModelIds, $broughtBackIds] = $result;

        $switchedModelIds = array_merge_recursive($undoneModelIds, $broughtBackIds);
        InvalidatePublishedWorkspaceFrontendCacheAction::run($changedModelIds, $switchedModelIds);
        // Stored pages were recorded against the rows this rollback took off live. One that was not is found by the address
        // of the page that came back, or of the page whose words came back or went.
        ClearStoredPagesForPublishedRowsAction::run($undoneModelIds, $switchedModelIds);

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
     * The sites where {@see self::rollbackTo()} would change something, to tell a person before they decide. It reads what is
     * live and what the releases list. The roll back itself goes by what it changes.
     */
    public function sitesChangedBy(Version $target): RecordSites
    {
        $schema = new TableColumnCache;
        $sites = new RecordSites($schema);

        foreach ($this->registry::all() as $modelClass => $registeredDraftable) {
            $model = new $modelClass;
            $targetIds = $target->manifestIdsFor($modelClass);
            $sites->add($modelClass, $this->stillLive($modelClass, [...$this->idsPublishedAfter($target, $modelClass, $targetIds), ...$this->idsRemovedBy($target, $modelClass, $targetIds)]));

            if (UpdateLiveRow::handles($modelClass)) {
                $sites->add($modelClass, new UpdateLiveRow($schema)->idsToRestore($target, $modelClass, $targetIds));
            } elseif ($registeredDraftable->naturalKey !== []) {
                $sites->addRows(new OverwrittenRows($schema)->missing($target, $modelClass, $targetIds));
            }

            if ($this->usesSoftDeletes($model)) {
                $offLive = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNotNull('deleted_at')->pluck($model->getKeyName());
                $sites->add($modelClass, array_intersect(RecordKeys::all($offLive), $targetIds));
            }
        }

        return $sites;
    }

    /**
     * The names of what somebody saved on the live site after the last release that wrote it, and that rolling back to
     * this release takes off the site or writes over, to tell a person before they decide.
     *
     * @return list<string>
     */
    public function savedOnLiveSince(Version $target): array
    {
        $names = [];

        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
            $model = new $modelClass;
            $targetIds = $target->manifestIdsFor($modelClass);
            $ids = $this->stillLive($modelClass, [
                ...$this->idsPublishedAfter($target, $modelClass, $targetIds),
                ...$this->idsRemovedBy($target, $modelClass, $targetIds),
                ...(UpdateLiveRow::handles($modelClass) ? new UpdateLiveRow()->idsToRestore($target, $modelClass, $targetIds) : []),
            ]);

            if ($ids === [] || ! $model->usesTimestamps()) {
                continue;
            }

            $releasedAt = PublishingRevision::query()
                ->where('revisionable_type', $modelClass)
                ->whereIn('revisionable_id', $ids)
                ->groupBy('revisionable_id')
                ->selectRaw('revisionable_id, max(created_at) as released_at')
                ->toBase()
                ->pluck('released_at', 'revisionable_id');

            $owners = array_filter(self::NAMED_BY, $model->isRelation(...));

            foreach ($modelClass::query()->withoutGlobalScopes()->with($owners)->whereKey($ids)->get() as $live) {
                $released = $releasedAt->get(RecordKeys::of($live));
                $saved = $live->getAttribute((string) $live->getUpdatedAtColumn());

                if (is_string($released) && $saved instanceof DateTimeInterface && $saved > Date::parse($released)) {
                    $names[] = $this->nameOf($live);
                }
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /** What a person calls this record. Words and addresses go by the page they belong to. */
    private function nameOf(Model $record): string
    {
        foreach (self::NAMED_BY as $owner) {
            if ($record->isRelation($owner) && $record->getAttribute($owner) instanceof Model) {
                return $this->nameOf($record->getAttribute($owner));
            }
        }

        $name = $record->getAttributes()['name'] ?? $record->getAttributes()['title'] ?? null;

        return is_string($name) ? $name : '';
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

        // A release that changed a live row did not put it there.
        if (UpdateLiveRow::handles($modelClass)) {
            $query->whereNull('before_payload');
        }

        return array_values(array_diff(array_unique(RecordKeys::all($query->pluck('revisionable_id'))), $targetIds));
    }

    /**
     * Ids of rows that are live again although a release up to the target removed the record: a roll back to an earlier
     * release brought it back, and going forward has to take it off once more.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return list<int>
     */
    private function idsRemovedBy(Version $target, string $modelClass, array $targetIds): array
    {
        $model = new $modelClass;

        if (! $this->usesSoftDeletes($model) || ! new TableColumnCache()->hasColumn($model->getTable(), 'uuid')) {
            return [];
        }

        $removed = PublishingRevision::query()
            ->where('revisionable_type', $modelClass)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereNotNull('revisionable_uuid')
            ->whereIn('version_id', Version::query()->where('number', '<=', $target->number)->whereNull('rollback_of_version_id')->select('id'))
            ->orderBy('id')
            ->get(['id', 'revisionable_uuid', 'after_payload'])
            // The last release that had the record decides.
            ->keyBy('revisionable_uuid')
            ->filter(static fn (PublishingRevision $revision): bool => data_get($revision->after_payload, 'deleted_at') !== null)
            ->keys();

        if ($removed->isEmpty()) {
            return [];
        }

        return array_values(array_diff(RecordKeys::all($modelClass::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->whereIn('uuid', $removed->all())
            ->pluck($model->getKeyName())), $targetIds));
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function stillLive(string $modelClass, array $ids): array
    {
        $model = new $modelClass;

        return RecordKeys::all($modelClass::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->when($this->usesSoftDeletes($model), static fn (Builder $live): Builder => $live->whereNull('deleted_at'))
            ->whereKey($ids)
            ->pluck($model->getKeyName()));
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
            throw new RollbackRefusedException(sprintf(
                'Version #%d cannot be used as a rollback target: it has an empty manifest.',
                $target->id,
            ), (string) __('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
        }

        $registeredModelClasses = array_keys($this->registry::all());
        $missingModelClasses = array_values(array_diff($registeredModelClasses, array_keys($manifest)));

        if ($missingModelClasses !== []) {
            throw new RollbackRefusedException(sprintf(
                'Version #%d cannot be used as a rollback target: it is missing manifest entries for %s.',
                $target->id,
                implode(', ', $missingModelClasses),
            ), (string) __('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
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
}
