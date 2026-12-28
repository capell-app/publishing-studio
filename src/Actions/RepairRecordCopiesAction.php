<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Data\RecordCopyRepairData;
use Capell\PublishingStudio\DryRunRollback;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Exceptions\IndistinguishableRecordsException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\References\ContentHistory;
use Capell\PublishingStudio\References\CopyContent;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\RecordReferences;
use Capell\PublishingStudio\References\ReferenceKind;
use Capell\PublishingStudio\Support\PageWords;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

/**
 * Repairs records that older versions copied or published, using only what is
 * stored: the mark a draft leaves on the live row it came from, and the row
 * each release says it replaced. Where that does not settle it, the records
 * are left alone and reported.
 *
 * Every record is repaired in a transaction of its own, and the ids kept inside
 * JSON in one at the end, because that means reading each column. It can be
 * stopped at any point and run again.
 *
 * @method static RecordCopyRepairData run(bool $dryRun = false)
 */
final class RepairRecordCopiesAction
{
    use AsFake;
    use AsObject;

    private readonly TableColumnCache $schema;

    private readonly RecordIdentity $identity;

    private ContentHistory $history;

    /** @var array<class-string<Model>, array<int, int>> replaced id to live id */
    private array $replaced = [];

    public function __construct()
    {
        $this->schema = new TableColumnCache;
        $this->identity = new RecordIdentity($this->schema);
    }

    public function handle(bool $dryRun = false): RecordCopyRepairData
    {
        $report = new RecordCopyRepairData;

        $this->history = new ContentHistory;
        $this->replaced = [];

        foreach (WorkspaceRegistry::all() as $modelClass => $registered) {
            $table = (new $modelClass)->getTable();

            if (! ($registered->rule->replacesLive ?? false) || ! $this->schema->hasColumn($table, 'uuid') || ! $this->schema->hasColumn($table, 'deleted_at')) {
                continue;
            }

            foreach ($this->liveRows($table)->whereNull('uuid')->orderBy('id')->pluck('id') as $id) {
                $this->apply($report, $dryRun, function (RecordCopyRepairData $done) use ($modelClass, $id): void {
                    $this->identify($modelClass, RecordKeys::int($id), $done);
                });
            }

            foreach ($this->sharedUuids($table) as $uuid) {
                $this->apply($report, $dryRun, function (RecordCopyRepairData $done) use ($modelClass, $uuid): void {
                    if ($this->separate($modelClass, $uuid, $done)) {
                        $this->relink($modelClass, $uuid, $done);
                    }
                }, RecordLocks::forCopies($modelClass, $uuid, $this->schema));
            }

            foreach (is_a($modelClass, Pageable::class, true) ? $this->deletedUuids($table) : [] as $uuid) {
                $this->apply($report, $dryRun, function (RecordCopyRepairData $done) use ($modelClass, $uuid): void {
                    $page = $modelClass::query()->withoutGlobalScopes()->where('uuid', $uuid)->where('workspace_id', 0)->latest('deleted_at')->orderByDesc('id')->firstOrFail();
                    $done->relinked += new PageWords()->handBackReplaced($page, $this->identity->otherVersions($page));
                }, RecordLocks::forCopies($modelClass, $uuid, $this->schema));
            }
        }

        $this->apply($report, $dryRun, function (RecordCopyRepairData $done): void {
            $done->relinked += new MoveRecordReferences($this->schema)->moveJson($this->replaced);

            // A child that moved to the live copy of its parent moved in the tree as well.
            foreach (array_keys($this->replaced) as $modelClass) {
                if (RecordTree::isTree($modelClass)) {
                    new RecordTree($this->schema)->renumber($modelClass);
                }
            }
        });

        return $report;
    }

    /** @param  Closure(RecordCopyRepairData): mixed  $repair */
    private function apply(RecordCopyRepairData $report, bool $dryRun, Closure $repair, ?RecordLocks $copies = null): void
    {
        $done = new RecordCopyRepairData;

        try {
            DB::transaction(static function () use ($repair, $done, $dryRun, $copies): void {
                RecordTree::waitForTurn(Page::class);
                // As a publish does, so the two wait for each other instead of each holding what the other needs.
                Version::query()->where('is_live', true)->lockForUpdate()->value('id');
                $copies?->take();
                $repair($done);
                throw_if($dryRun, DryRunRollback::class);
            });
        } catch (DryRunRollback) {
            // Everything it did is undone; what it counted is the answer.
        }

        $report->add($done);
    }

    /** @param  class-string<Model>  $modelClass */
    private function identify(string $modelClass, int $id, RecordCopyRepairData $done): void
    {
        $live = $modelClass::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($id);
        $workspaceId = RecordKeys::int($live->getAttribute('shadowed_by_workspace_id'));
        $draft = $workspaceId === 0 ? null : $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereNull('uuid')->first();

        try {
            $draft instanceof Model ? $this->identity->replacedBy($draft) : $this->identity->ensureUuid($live);
            $done->identified++;
        } catch (IndistinguishableRecordsException) {
            $this->leave($done, $modelClass, [$id], 'its workspace holds several drafts that have no identity');
        }
    }

    /**
     * Gives each record that shares a uuid its own, and leaves one live copy of each record.
     *
     * @param  class-string<Model>  $modelClass
     * @return bool whether the rows still sharing the uuid are copies of one record
     */
    private function separate(string $modelClass, string $uuid, RecordCopyRepairData $done): bool
    {
        $prototype = new $modelClass;
        $table = $prototype->getTable();
        $rows = DB::table($table)->where('uuid', $uuid)->orderBy('id')->lockForUpdate()->get(['id', 'workspace_id', 'shadowed_by_workspace_id', 'deleted_at', 'created_at']);
        $live = $rows->filter(static fn (stdClass $row): bool => (int) $row->workspace_id === 0 && $row->deleted_at === null);
        $liveIds = RecordKeys::all($live->pluck('id'));

        /** @var array<string, list<int>> $records live ids by the record they are copies of */
        $records = [];
        $published = [];

        foreach ($liveIds as $liveId) {
            $versions = $this->identity->versionsOf($prototype, $uuid, $liveId);
            sort($versions);
            $record = implode(',', $versions);
            $records[$record][] = $liveId;

            if (count($versions) > 1) {
                $published[$record] = true;
            }
        }

        // A draft marks the live row it came from. One without a mark could belong to any of them.
        $drafts = $rows->filter(static fn (stdClass $row): bool => (int) $row->workspace_id !== 0);
        $origins = $live->filter(static fn (stdClass $row): bool => (int) $row->shadowed_by_workspace_id !== 0)->groupBy('shadowed_by_workspace_id');

        if (count($records) > 1) {
            // The original is the one with a release history, or else the one made first.
            $original = array_key_first($published) ?? array_key_first($records);
            $copies = $live->whereNotIn('id', $records[$original]);

            // Until replicating gave a copy its own uuid, publishing one of the two could replace the other, and
            // moved the links of both. Only a history that ended before the copy was made is certain to be right.
            $lastPublish = $published === [] ? null : PublishingRevision::query()->where('revisionable_type', $modelClass)->where('revisionable_uuid', $uuid)
                ->where('event_type', PublishingRevisionEventEnum::Published->value)->whereNotNull('before_payload')->max('created_at');

            if (count($published) > 1 || (is_string($lastPublish) && $copies->contains(static fn (stdClass $copy): bool => $copy->created_at === null || (string) $copy->created_at <= $lastPublish))) {
                $this->leave($done, $modelClass, $liveIds, 'one is a copy of the other and both share an identity, but one was published since the copy was made, so links may already be mixed up: check the pages that show them');

                return false;
            }

            if ($drafts->contains(static fn (stdClass $draft): bool => count($origins->get($draft->workspace_id, [])) !== 1)) {
                $this->leave($done, $modelClass, $liveIds, 'one is a copy of the other, and a draft does not say which it belongs to: publish or discard the draft, then run this again');

                return false;
            }

            foreach ($records as $record => $ids) {
                if ($record !== $original) {
                    $this->giveOwnUuid($modelClass, $uuid, $ids[0], $live->first(static fn (stdClass $row): bool => (int) $row->id === $ids[0] && (int) $row->shadowed_by_workspace_id !== 0));
                    $done->identified++;
                }
            }

            $liveIds = $records[$original];
        }

        if (count($liveIds) > 1) {
            // Rolling back and then forward left both live. The live release says which of them it put there.
            $released = array_values(array_intersect($liveIds, Version::currentLive()?->manifestIdsFor($modelClass) ?? []));

            if (count($released) !== 1) {
                $this->leave($done, $modelClass, $liveIds, 'they are two live copies of one record, and the live release does not say which it put there: delete the one that is not wanted');

                return false;
            }

            $kept = $modelClass::query()->withoutGlobalScopes()->findOrFail($released[0]);
            $extra = array_values(array_diff($liveIds, $released));
            $done->relinked += new MoveRecordReferences($this->schema)->moveLinks($kept, [], $extra);
            $modelClass::query()->withoutGlobalScopes()->whereKey($extra)->delete();
            $done->takenOffLive += count($extra);
        }

        return $liveIds !== [];
    }

    /** @param  class-string<Model>  $modelClass */
    private function giveOwnUuid(string $modelClass, string $sharedUuid, int $id, ?stdClass $marked): void
    {
        $table = (new $modelClass)->getTable();
        $uuid = (string) Str::uuid();
        $before = (array) DB::table($table)->where('id', $id)->first();
        DB::table($table)->where('id', $id)->update(['uuid' => $uuid]);

        if (! $marked instanceof stdClass) {
            return;
        }

        DB::table($table)->where('uuid', $sharedUuid)->where('workspace_id', $marked->shadowed_by_workspace_id)->update(['uuid' => $uuid]);

        // The new uuid is not an edit, so the draft must not be told its live row changed.
        if ($this->schema->hasTable(TableName::resolve(WorkspaceForkRevisions::TABLE))) {
            $forks = new WorkspaceForkRevisions($this->schema);
            $forks->followMovedReference($modelClass, $before, [...$before, 'uuid' => $uuid]);
            $workspaceId = RecordKeys::int($marked->shadowed_by_workspace_id);
            $forks->recordContent($workspaceId, $uuid, $forks->contentNotes($workspaceId, $sharedUuid));
            $forks->forgetContent($workspaceId, $sharedUuid);
            DB::table(TableName::resolve(WorkspaceForkRevisions::TABLE))
                ->where('workspace_id', $marked->shadowed_by_workspace_id)->where('draftable_type', $modelClass)->where('draftable_uuid', $sharedUuid)
                ->update(['draftable_uuid' => $uuid]);
        }
    }

    /**
     * Points links that earlier publishes left behind at the live copy.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function relink(string $modelClass, string $uuid, RecordCopyRepairData $done): void
    {
        $live = $modelClass::query()->withoutGlobalScopes()->where('uuid', $uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
        $versions = $this->identity->otherVersions($live);
        $replacedIds = array_values(array_diff(RecordKeys::all($this->identity->rowsSharing($live, $uuid)->pluck('id')), [RecordKeys::of($live)]));

        if ($versions === [] && $replacedIds !== []) {
            if ($this->rowsAt($live, $replacedIds, ReferenceKind::Link) !== []) {
                $this->leave($done, $modelClass, [RecordKeys::of($live), ...$replacedIds], 'links still point at deleted copies, and the release history does not say whether those were this record');
            }

            return;
        }

        $done->relinked += new MoveRecordReferences($this->schema)->moveLinks($live, [], $versions);
        $done->relinked += $live instanceof Pageable ? new PageWords()->handBackReplaced($live, $versions) : 0;
        $this->replaced[$modelClass] = array_fill_keys($versions, RecordKeys::of($live)) + ($this->replaced[$modelClass] ?? []);

        // A copy whose content was written down when it left live has what its own release had, and nothing was lost.
        $unwritten = array_values(array_filter($versions, fn (int $id): bool => ! $this->history->whenLastLive($modelClass, $id, $uuid) instanceof CopyContent));
        $behind = $unwritten === [] ? [] : array_diff_key(
            $this->rowsAt($live, $unwritten, ReferenceKind::Content),
            $this->rowsAt($live, [RecordKeys::of($live)], ReferenceKind::Content),
        );

        if ($behind !== []) {
            $this->leave($done, $modelClass, [RecordKeys::of($live)], sprintf('an earlier publish left its %s behind; roll back to see them, or add them again', implode(', ', array_keys($behind))));
        }
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, list<int>> row keys by the table they are in
     */
    private function rowsAt(Model $record, array $ids, ReferenceKind $kind): array
    {
        $found = [];

        foreach (RecordReferences::for($record::class, $kind) as $reference) {
            if (! $this->schema->hasColumn($reference->tableName(), $reference->idColumn)) {
                continue;
            }

            $keys = DB::table($reference->tableName())->whereIn($reference->idColumn, array_map(strval(...), $ids))
                ->when($reference->typeColumn !== null, static fn (Builder $query): Builder => $query->whereIn((string) $reference->typeColumn, RecordReferences::typesOf($record)))
                ->pluck($reference->rowKey);

            if ($keys->isNotEmpty()) {
                $found[$reference->table] = [...$found[$reference->table] ?? [], ...RecordKeys::all($keys)];
            }
        }

        return $found;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<int>  $ids
     */
    private function leave(RecordCopyRepairData $done, string $modelClass, array $ids, string $reason): void
    {
        $name = DB::table((new $modelClass)->getTable())->where('id', $ids[0])->value('name');
        $done->left[] = ['type' => class_basename($modelClass), 'name' => is_string($name) ? $name : '', 'ids' => $ids, 'reason' => $reason];
    }

    private function liveRows(string $table): Builder
    {
        return DB::table($table)->where('workspace_id', 0)->whereNull('deleted_at');
    }

    /** @return list<string> uuids held by several rows that were live, none of which still is */
    private function deletedUuids(string $table): array
    {
        return array_values(array_filter(DB::table($table)->where('workspace_id', 0)->whereNotNull('uuid')->groupBy('uuid')
            ->havingRaw('count(*) > 1 and sum(case when deleted_at is null then 1 else 0 end) = 0')
            ->orderBy('uuid')->pluck('uuid')->all(), is_string(...)));
    }

    /** @return list<string> uuids held by a live row and at least one other row that is or was live */
    private function sharedUuids(string $table): array
    {
        return array_values(array_filter(DB::table($table)->where('workspace_id', 0)->whereNotNull('uuid')->groupBy('uuid')
            ->havingRaw('count(*) > 1 and sum(case when deleted_at is null then 1 else 0 end) > 0')
            ->orderBy('uuid')->pluck('uuid')->all(), is_string(...)));
    }
}
