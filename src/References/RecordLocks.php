<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\Core\Models\Layout;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The one order in which everything that moves records from copy to copy takes its locks: the turn in the page tree first,
 * where a page gets or loses a place ({@see RecordTree::waitForTurn()}), then the live release, where there is one to take, then the layouts, then every copy of each record. Whatever is placed on a page is written by code
 * that locks the page too, so a save either comes first and is seen, or waits and finds that its page was replaced.
 *
 * Look up what to lock before the transaction starts, and {@see self::take()} the locks as its first statements. MySQL shows a
 * transaction the data as it was at its first ordinary read, so one that reads before it has the locks misses a save it
 * waited for.
 */
final readonly class RecordLocks
{
    /**
     * @param  array<class-string<Model>, list<int>>  $updated  rows a draft changes in place, by id
     * @param  array<class-string<Model>, list<string>>  $replaced  records whose copies take each other's place, by uuid
     * @param  list<int>  $layoutIds  the layouts those pages use, which a layout save locks before it touches their items
     */
    private function __construct(private array $updated, private array $replaced, private array $layoutIds) {}

    /** Everything a workspace has a draft of. */
    public static function forWorkspace(Workspace $workspace, TableColumnCache $schema = new TableColumnCache): self
    {
        $updated = [];
        $replaced = [];

        foreach (self::lockedClasses($schema) as $modelClass) {
            $rows = DB::table((new $modelClass)->getTable());

            if (UpdateLiveRow::handles($modelClass)) {
                $updated[$modelClass] = RecordKeys::all($rows->where('workspace_id', $workspace->id)->orWhere('shadowed_by_workspace_id', $workspace->id)->pluck('id'));

                continue;
            }

            $replaced[$modelClass] = self::uuids($rows->where('workspace_id', $workspace->id)->pluck('uuid')->all());
        }

        return self::with($updated, $replaced, $schema);
    }

    /** Everything a roll back to this release takes off live or brings back. */
    public static function forRollback(Version $target, TableColumnCache $schema = new TableColumnCache): self
    {
        $updated = [];
        $replaced = [];

        foreach (self::lockedClasses($schema) as $modelClass) {
            $targetIds = RecordKeys::all($target->manifestIdsFor($modelClass));

            if (UpdateLiveRow::handles($modelClass)) {
                $updated[$modelClass] = $targetIds;

                continue;
            }

            $table = (new $modelClass)->getTable();
            $liveIds = RecordKeys::all(DB::table($table)->where('workspace_id', 0)
                ->when($schema->hasColumn($table, 'deleted_at'), static fn ($query) => $query->whereNull('deleted_at'))->pluck('id'));
            $changing = [...array_diff($liveIds, $targetIds), ...array_diff($targetIds, $liveIds)];
            $replaced[$modelClass] = $changing === [] ? [] : self::uuids(DB::table($table)->whereIn('id', $changing)->pluck('uuid')->all());
        }

        return self::with($updated, $replaced, $schema);
    }

    /** @param  class-string<Model>  $modelClass */
    public static function forCopies(string $modelClass, string $uuid, TableColumnCache $schema = new TableColumnCache): self
    {
        return self::with([], self::isLocked($modelClass, $schema) ? [$modelClass => self::uuids([$uuid])] : [], $schema);
    }

    /**
     * Holds the record a draft is started from or saved to. It refuses when that is not what the person has open any more: a
     * release put another copy in its place, the draft itself went live, or somebody saved it a moment ago.
     */
    public static function holdForDraft(Model $record): void
    {
        $was = $record->getRawOriginal();
        $uuid = $was['uuid'] ?? null;
        $table = $record->getTable();

        if (! is_string($uuid) || ! array_key_exists('workspace_id', $was) || UpdateLiveRow::handles($record::class)
            || ((WorkspaceRegistry::all()[$record::class] ?? null)?->rule->belongsToAnother ?? false)) {
            return;
        }

        $layoutIds = array_key_exists('layout_id', $was) ? self::layoutIds($table, [$uuid]) : [];
        new self([], [$record::class => [$uuid]], $layoutIds)->take();
        $now = DB::table($table)->where($record->getKeyName(), $record->getKey())->lockForUpdate()->first();
        $isLive = RecordKeys::int($was['workspace_id']) === 0;

        $wasSaved = isset($now->updated_at, $was['updated_at']) && $now->updated_at > $was['updated_at'];
        $wasReplaced = $isLive && ($now->deleted_at ?? null) !== null
            && DB::table($table)->where('uuid', $uuid)->where('workspace_id', 0)->whereNull('deleted_at')->lockForUpdate()->exists();

        if ($now === null || RecordKeys::int($now->workspace_id) !== RecordKeys::int($was['workspace_id']) || $wasReplaced || ($isLive && $wasSaved)) {
            throw RecordInUseException::changedElsewhere();
        }
    }

    /** Must run inside a transaction, before it reads anything else. */
    public function take(): void
    {
        foreach ($this->updated as $modelClass => $ids) {
            $this->lock($modelClass, 'id', $ids);
        }

        $sharedLayoutIds = array_values(array_diff($this->layoutIds, $this->updated[Layout::class] ?? []));

        if ($sharedLayoutIds !== []) {
            // A page only needs its layout to stay as it is, so two pages on one layout can be published or drafted at once.
            DB::table((new Layout)->getTable())->whereIn('id', $sharedLayoutIds)->orderBy('id')->sharedLock()->get(['id']);
        }

        foreach ($this->replaced as $modelClass => $uuids) {
            $this->lock($modelClass, 'uuid', $uuids);
        }
    }

    /**
     * @param  array<class-string<Model>, list<int>>  $updated
     * @param  array<class-string<Model>, list<string>>  $replaced
     */
    private static function with(array $updated, array $replaced, TableColumnCache $schema): self
    {
        $layoutIds = [];

        foreach (array_filter($replaced) as $modelClass => $uuids) {
            $table = (new $modelClass)->getTable();
            $layoutIds = [...$layoutIds, ...($schema->hasColumn($table, 'layout_id') ? self::layoutIds($table, $uuids) : [])];
        }

        return new self(array_filter($updated), array_filter($replaced), array_values(array_unique($layoutIds)));
    }

    /**
     * @param  list<string>  $uuids
     * @return list<int>
     */
    private static function layoutIds(string $table, array $uuids): array
    {
        return RecordKeys::all(DB::table($table)->whereIn('uuid', $uuids)->whereNotNull('layout_id')->distinct()->pluck('layout_id'));
    }

    /** @return list<class-string<Model>> */
    private static function lockedClasses(TableColumnCache $schema): array
    {
        return array_values(array_filter(WorkspaceRegistry::modelClasses(), static fn (string $modelClass): bool => self::isLocked($modelClass, $schema)));
    }

    /**
     * Records are, not the parts that belong to one: those are only written with their record.
     *
     * @param  class-string<Model>  $modelClass
     */
    private static function isLocked(string $modelClass, TableColumnCache $schema): bool
    {
        $table = (new $modelClass)->getTable();

        return ! ((WorkspaceRegistry::all()[$modelClass] ?? null)?->rule->belongsToAnother ?? false)
            && $schema->hasColumn($table, 'workspace_id')
            && (UpdateLiveRow::handles($modelClass) || $schema->hasColumn($table, 'uuid'));
    }

    /**
     * @param  array<array-key, mixed>  $uuids
     * @return list<string>
     */
    private static function uuids(array $uuids): array
    {
        $uuids = array_unique(array_filter($uuids, static fn (mixed $uuid): bool => is_string($uuid) && $uuid !== ''));
        sort($uuids);

        return $uuids;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<int>|list<string>  $values
     */
    private function lock(string $modelClass, string $column, array $values): void
    {
        if ($values !== []) {
            DB::table((new $modelClass)->getTable())->whereIn($column, $values)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }
}
