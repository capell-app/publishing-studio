<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stringable;

/**
 * Per-row optimistic concurrency for workspaces.
 *
 * When a workspace forks a live row, the live row's stored state is
 * fingerprinted and recorded against the workspace. Before publish, the live
 * row is fingerprinted again: any difference means live was edited outside
 * the workspace (directly, by an import, or by another tool) and publishing
 * would silently overwrite that edit, so it is reported as a conflict.
 *
 * Only rows carrying a `uuid` are tracked, because those are the rows the
 * publisher replaces on live.
 */
final class WorkspaceForkRevisions
{
    public const string TABLE = 'workspace_fork_revisions';

    /**
     * Columns that move without anyone editing the record: bookkeeping that
     * the workspace flow itself writes, and analytics counters.
     *
     * @var list<string>
     */
    private const array IGNORED_COLUMNS = [
        'updated_at',
        'workspace_id',
        'shadowed_by_workspace_id',
        'last_hit_at',
    ];

    public function __construct(private readonly TableColumnCache $schema = new TableColumnCache) {}

    /**
     * Record the live row's state at fork time. The first fork wins: a later
     * re-fork of the same row by the same workspace keeps the original
     * baseline so edits made in between are still detected.
     */
    public function recordFork(Model $liveRecord, Workspace $workspace): void
    {
        $uuid = $liveRecord->getAttributes()['uuid'] ?? null;

        if (! is_string($uuid) || $uuid === '' || ! $this->available()) {
            return;
        }

        $row = $this->liveRowByKey($liveRecord);

        if ($row === null) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
            'workspace_id' => $workspace->id,
            'draftable_type' => $liveRecord::class,
            'draftable_uuid' => $uuid,
            'live_key' => $this->stringValue($liveRecord->getKey()),
            'fingerprint' => $this->fingerprint($row),
            'live_updated_at' => $row['updated_at'] ?? null,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Accept the current live state as the new baseline (the editor chose to
     * keep the workspace version after reviewing the live change).
     *
     * @param  class-string<Model>  $modelClass
     */
    public function rebaseline(Workspace $workspace, string $modelClass, string $uuid): void
    {
        if (! $this->available()) {
            return;
        }

        $live = $this->liveRowByUuid($modelClass, $uuid);

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $workspace->id)
            ->where('draftable_type', $modelClass)
            ->where('draftable_uuid', $uuid)
            ->delete();

        if ($live === null) {
            return;
        }

        $keyName = (new $modelClass)->getKeyName();

        DB::table(TableName::resolve(self::TABLE))->insert([
            'workspace_id' => $workspace->id,
            'draftable_type' => $modelClass,
            'draftable_uuid' => $uuid,
            'live_key' => $this->stringValue($live[$keyName] ?? ''),
            'fingerprint' => $this->fingerprint($live),
            'live_updated_at' => $live['updated_at'] ?? null,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function forget(Workspace $workspace, string $modelClass, string $uuid): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $workspace->id)
            ->where('draftable_type', $modelClass)
            ->where('draftable_uuid', $uuid)
            ->delete();
    }

    public function forgetWorkspace(Workspace $workspace): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspace->id)->delete();
    }

    /**
     * Copy every fork baseline from one workspace to another, so a cloned
     * workspace keeps detecting live edits made since the original fork.
     */
    public function copy(Workspace $source, Workspace $target): void
    {
        if (! $this->available()) {
            return;
        }

        $now = CarbonImmutable::now();

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $source->id)
            ->orderBy('id')
            ->get()
            ->each(static function (object $record) use ($target, $now): void {
                DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
                    'workspace_id' => $target->id,
                    'draftable_type' => $record->draftable_type,
                    'draftable_uuid' => $record->draftable_uuid,
                    'live_key' => $record->live_key,
                    'fingerprint' => $record->fingerprint,
                    'live_updated_at' => $record->live_updated_at,
                    'created_at' => $now,
                ]);
            });
    }

    /**
     * The uuids of the workspace's rows whose live counterpart changed since
     * the fork. Workspace rows with no recorded baseline (forked before
     * baselines existed) fall back to comparing the live row's `updated_at`
     * with the workspace row's own `created_at`, its fork time.
     *
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    public function conflictingUuids(Workspace $workspace, string $modelClass, bool $lockLive = false): array
    {
        $model = new $modelClass;
        $table = $model->getTable();
        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, 'uuid')) {
            return [];
        }

        $hasCreatedAt = $this->schema->hasColumn($table, 'created_at');
        $workspaceRows = DB::table($table)
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('uuid')
            ->get($hasCreatedAt ? ['uuid', 'created_at'] : ['uuid']);

        if ($workspaceRows->isEmpty()) {
            return [];
        }

        $baselines = $this->available()
            ? DB::table(TableName::resolve(self::TABLE))
                ->where('workspace_id', $workspace->id)
                ->where('draftable_type', $modelClass)
                ->pluck('fingerprint', 'draftable_uuid')
                ->all()
            : [];

        $conflicts = [];

        foreach ($workspaceRows as $workspaceRow) {
            $uuid = (string) $workspaceRow->uuid;
            $live = $this->liveRowByUuid($modelClass, $uuid, $lockLive);
            $baseline = $baselines[$uuid] ?? null;

            if (is_string($baseline)) {
                if ($live === null || ! hash_equals($baseline, $this->fingerprint($live))) {
                    $conflicts[] = $uuid;
                }

                continue;
            }

            if ($live === null) {
                continue;
            }

            $forkedAt = $hasCreatedAt ? $workspaceRow->created_at : null;
            $forkedAt ??= $workspace->updated_at;

            if ($this->updatedAfter($live['updated_at'] ?? null, $forkedAt)) {
                $conflicts[] = $uuid;
            }
        }

        return array_values(array_unique($conflicts));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function fingerprint(array $row): string
    {
        $tracked = array_filter(
            $row,
            static fn (string $column): bool => ! in_array($column, self::IGNORED_COLUMNS, true)
                && ! str_ends_with($column, '_count'),
            ARRAY_FILTER_USE_KEY,
        );

        ksort($tracked);

        return hash('sha256', json_encode(
            array_map(
                fn (mixed $value): ?string => $value === null ? null : $this->stringValue($value),
                $tracked,
            ),
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function liveRowByKey(Model $liveRecord): ?array
    {
        $row = DB::table($liveRecord->getTable())
            ->where($liveRecord->getKeyName(), $liveRecord->getKey())
            ->where('workspace_id', 0)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * The live row the publisher would replace for this uuid.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<string, mixed>|null
     */
    private function liveRowByUuid(string $modelClass, string $uuid, bool $lock = false): ?array
    {
        $table = (new $modelClass)->getTable();

        $query = DB::table($table)
            ->where('workspace_id', 0)
            ->where('uuid', $uuid);

        if ($this->schema->hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    private function updatedAfter(mixed $liveUpdatedAt, mixed $forkedAt): bool
    {
        if ($liveUpdatedAt === null || $forkedAt === null) {
            return false;
        }

        $live = CarbonImmutable::parse($liveUpdatedAt instanceof DateTimeInterface ? $liveUpdatedAt->format(DATE_ATOM) : $this->stringValue($liveUpdatedAt));
        $fork = CarbonImmutable::parse($forkedAt instanceof DateTimeInterface ? $forkedAt->format(DATE_ATOM) : $this->stringValue($forkedAt));

        return $live->greaterThan($fork);
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function available(): bool
    {
        return Schema::hasTable(TableName::resolve(self::TABLE));
    }
}
