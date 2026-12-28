<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Exceptions\IndistinguishableRecordsException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Says which rows are copies of one record. They share a uuid, but so does a
 * replicated record made before replicating gave each its own. What tells the
 * two apart is stored: a draft marks the live row it came from, and each
 * publish records which row replaced which.
 */
final readonly class RecordIdentity
{
    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /** Gives a record a uuid before a draft is made of it, or nothing could match the two later. */
    public function ensureUuid(Model $record): void
    {
        if (! $record->exists || RecordUuidResolver::resolve($record) !== null || ! $this->schema->hasColumn($record->getTable(), 'uuid')) {
            return;
        }

        $uuid = (string) Str::uuid();
        DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->update(['uuid' => $uuid]);
        $record->setAttribute('uuid', $uuid);
        $record->syncOriginalAttribute('uuid');
    }

    /**
     * The live row a draft replaces when it is published, if there is one. When
     * that row was deleted since, it is returned all the same: what referred to
     * it belongs to the draft now.
     *
     * @throws IndistinguishableRecordsException when stored data cannot say which row that is
     */
    public function replacedBy(Model $draft): ?Model
    {
        $workspaceId = RecordKeys::int($draft->getAttribute('workspace_id'));
        $uuid = RecordUuidResolver::resolve($draft);

        if ($uuid === null) {
            return $this->pairWithoutUuid($draft, $workspaceId);
        }

        $rows = $this->rowsSharing($draft, $uuid)->where('id', '!=', $draft->getKey());
        $live = RecordKeys::all($rows->whereNull('deleted_at')->pluck('id'));
        $origin = $workspaceId === 0 ? [] : RecordKeys::all($rows->where('shadowed_by_workspace_id', $workspaceId)->pluck('id'));

        if ($live === []) {
            $deleted = $origin === [] ? RecordKeys::all($rows->pluck('id')) : $origin;
            $last = end($deleted);

            return $last !== false && array_diff($deleted, $this->versionsOf($draft, $uuid, $last)) === [] ? $this->find($draft, $last) : null;
        }

        if (count($live) === 1 && $origin === []) {
            return $this->find($draft, $live[0]);
        }

        $candidates = array_values(array_intersect($live, $origin));

        if ($candidates === [] && $origin !== []) {
            // Another release replaced the row this draft came from: the draft replaces what that release put live.
            $candidates = array_values(array_intersect($live, $this->versionsOf($draft, $uuid, $origin[0])));
        }

        throw_if(count($candidates) !== 1, IndistinguishableRecordsException::class, $draft, count($live));

        return $this->find($draft, $candidates[0]);
    }

    /** The live row that publishing a draft changes, for a type whose live row keeps its id. Null for a new record. Lock it to write over it. */
    public function updatedBy(Model $draft, bool $lock = false): ?Model
    {
        $workspaceId = RecordKeys::int($draft->getAttribute('workspace_id'));
        $live = $draft::query()->withoutGlobalScopes()->where('workspace_id', 0)
            ->when($this->schema->hasColumn($draft->getTable(), 'deleted_at'), static fn (Builder $query): Builder => $query->whereNull('deleted_at'));
        $noted = new WorkspaceForkRevisions($this->schema)->notedLiveKey($workspaceId, $draft);

        if ($noted !== null) {
            return $live->whereKey($noted)->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->first();
        }

        $nameColumn = (WorkspaceRegistry::all()[$draft::class] ?? null)?->rule?->nameColumn;

        if ($nameColumn === null || $workspaceId === 0) {
            return null;
        }

        // A draft made before this was noted: the live row it marked, which has the same name.
        $marked = $live->clone()->where('shadowed_by_workspace_id', $workspaceId)->where($nameColumn, $draft->getAttribute($nameColumn))->limit(2)->get();

        if ($marked->count() !== 1) {
            return null;
        }

        // Found first and locked by its key, so no other row is held.
        return $lock ? $live->whereKey($marked->first()?->getKey())->lockForUpdate()->first() : $marked->first();
    }

    /**
     * Copies of this same record that stored releases prove, apart from the
     * record itself. Empty when a row sharing its uuid cannot be placed: links
     * at the others may then belong to that one.
     *
     * @return list<int>
     */
    public function otherVersions(Model $record): array
    {
        $uuid = RecordUuidResolver::resolve($record);

        if ($uuid === null) {
            return [];
        }

        $versions = $this->versionsOf($record, $uuid, RecordKeys::of($record));
        $stored = $this->rowsSharing($record, $uuid);

        if ($stored->contains(static fn (stdClass $row): bool => $row->deleted_at !== null && ! in_array($row->id, $versions, true))) {
            return [];
        }

        return array_values(array_diff(array_intersect(RecordKeys::all($stored->pluck('id')), $versions), [RecordKeys::of($record)]));
    }

    /**
     * The live rows that are copies of this same record, apart from itself.
     *
     * @return list<Model>
     */
    public function otherLiveVersions(Model $record): array
    {
        $uuid = RecordUuidResolver::resolve($record);

        if ($uuid === null) {
            return [];
        }

        $live = array_values(array_diff(RecordKeys::all($this->rowsSharing($record, $uuid)->whereNull('deleted_at')->pluck('id')), [RecordKeys::of($record)]));

        if ($live === []) {
            return [];
        }

        return array_values($record::query()->withoutGlobalScopes()
            ->whereIn($record->getKeyName(), array_intersect($live, $this->versionsOf($record, $uuid, RecordKeys::of($record))))
            ->get()->all());
    }

    /**
     * Every id that stored releases link to this one, itself included.
     *
     * @return list<int>
     */
    public function versionsOf(Model $record, string $uuid, int $id): array
    {
        $replacements = PublishingRevision::query()->toBase()
            ->where('revisionable_type', $record::class)
            ->where('revisionable_uuid', $uuid)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->get(['revisionable_id', 'before_payload->id as replaced_id']);

        $found = [$id => true];

        do {
            $before = count($found);

            foreach ($replacements as $replacement) {
                [$new, $old] = [(int) $replacement->revisionable_id, (int) $replacement->replaced_id];

                if ($old !== 0 && (isset($found[$new]) || isset($found[$old]))) {
                    $found[$new] = true;
                    $found[$old] = true;
                }
            }
        } while (count($found) > $before);

        return array_keys($found);
    }

    /** @return Collection<int, stdClass> */
    public function rowsSharing(Model $record, string $uuid): Collection
    {
        $table = $record->getTable();
        $optional = array_filter(['deleted_at', 'shadowed_by_workspace_id'], fn (string $column): bool => $this->schema->hasColumn($table, $column));

        return DB::table($table)->where('uuid', $uuid)->where('workspace_id', 0)->orderBy($record->getKeyName())
            ->get([$record->getKeyName() . ' as id', ...$optional])
            ->map(static function (stdClass $row): stdClass {
                $row->id = (int) $row->id;
                $row->deleted_at ??= null;
                $row->shadowed_by_workspace_id = (int) ($row->shadowed_by_workspace_id ?? 0);

                return $row;
            });
    }

    /** A draft made before its type had uuids is known only by the mark on the live row, which has to be the only one. */
    private function pairWithoutUuid(Model $draft, int $workspaceId): ?Model
    {
        $table = $draft->getTable();

        if ($workspaceId === 0 || ! $this->schema->hasColumn($table, 'shadowed_by_workspace_id')) {
            return null;
        }

        $marked = DB::table($table)->where('workspace_id', 0)->whereNull('uuid')->where('shadowed_by_workspace_id', $workspaceId)
            ->when($this->schema->hasColumn($table, 'deleted_at'), static fn ($query) => $query->whereNull('deleted_at'))
            ->pluck($draft->getKeyName());

        if ($marked->isEmpty()) {
            $this->ensureUuid($draft);

            return null;
        }

        $drafts = DB::table($table)->where('workspace_id', $workspaceId)->whereNull('uuid')->count();
        throw_if($marked->count() !== 1 || $drafts !== 1, IndistinguishableRecordsException::class, $draft, $marked->count());

        $live = $this->find($draft, $marked->first());

        if ($live instanceof Model) {
            $this->ensureUuid($live);
            DB::table($table)->where($draft->getKeyName(), $draft->getKey())->update(['uuid' => $live->getAttribute('uuid')]);
            $draft->setAttribute('uuid', $live->getAttribute('uuid'));
            $draft->syncOriginalAttribute('uuid');
        }

        return $live;
    }

    private function find(Model $like, mixed $id): ?Model
    {
        return $id === null ? null : $like::query()->withoutGlobalScopes()->whereKey($id)->first();
    }
}
