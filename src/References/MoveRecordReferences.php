<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use stdClass;

/**
 * Applies {@see RecordRule} when one copy of a record takes another's place:
 * the only code that moves rows from copy to copy, in a publish, a rollback, a
 * roll forward and the repair command alike.
 */
final readonly class MoveRecordReferences
{
    /** Before the table's name: heard by the package that owns the rows, which copies what belongs to them. */
    private const string COPIED = 'capell.references-copied: ';

    private const int SEARCHED_IDS = 25;

    private ReferenceRows $rows;

    public function __construct(private TableColumnCache $schema = new TableColumnCache)
    {
        $this->rows = new ReferenceRows($schema);
    }

    /**
     * Gives a draft its own copy of the content rows it starts with, such as tags and the items placed on a page.
     *
     * @return array<string, array<int, string|null>> the live rows it has a copy of, by reference name, with what {@see ComparedRows} notes about each
     */
    public function copyToDraft(Model $live, Model $draft): array
    {
        $notes = [];

        foreach ($this->copyContent($live, $draft) as $name => $copies) {
            foreach ($copies as $key => [$reference, $row, $copyKey]) {
                $notes[$name][$key] = ComparedRows::note($reference, $row, $copyKey);
            }
        }

        return $notes;
    }

    /**
     * Gives a copy of a draft what the draft has, and the notes that say which live rows it was made from.
     *
     * @param  array<string, array<int, string>>  $notes  the draft's own
     * @return array<string, array<int, string|null>>
     */
    public function copyDraft(Model $draft, Model $copy, array $notes): array
    {
        $copiedNotes = [];

        foreach (RecordReferences::for($draft::class, ReferenceKind::Content) as $reference) {
            if ($this->isCopied($reference) && isset($notes[$reference->name()])) {
                $copiedNotes[$reference->name()] = $notes[$reference->name()];
            }
        }

        foreach ($this->copyContent($draft, $copy) as $name => $copies) {
            $keys = array_map(static fn (array $made): int => $made[2], $copies);
            $copiedNotes[$name] = array_map(static fn (string $note): string => ComparedRows::forCopy($note, $keys), $copiedNotes[$name] ?? []);
        }

        return array_filter($copiedNotes);
    }

    /** Removes the rows a draft was given a copy of, with the draft. */
    public function discardCopied(Model $draft): void
    {
        foreach (RecordReferences::for($draft::class, ReferenceKind::Content) as $reference) {
            if (! $reference->isCopiedToDraft || ! $this->rows->exists($reference)) {
                continue;
            }

            $rows = $this->rows->rowsAt($reference, $draft, $draft->getKey());
            $keys = $this->rows->rowKeys((clone $rows)->lockForUpdate()->get([$reference->rowKey]), $reference);

            if ($keys !== []) {
                event('capell.references-discarding: ' . $reference->table, [$keys]);
                $rows->delete();
            }
        }
    }

    /**
     * The content rows of some copies of a record.
     *
     * @param  list<int>  $ids
     * @return array<string, list<int>> row keys by reference name
     */
    public function contentOf(Model $record, array $ids): array
    {
        $content = [];

        foreach ($ids === [] ? [] : RecordReferences::for($record::class, ReferenceKind::Content) as $reference) {
            if (! $this->rows->exists($reference)) {
                continue;
            }

            $keys = $this->rows->rowKeys($this->rows->lockedRowsAt($reference, $record, ...$ids)->get([$reference->rowKey]), $reference);

            if ($keys !== []) {
                $content[$reference->name()] = array_values(array_unique($keys));
            }
        }

        return $content;
    }

    /**
     * @param  list<int>  $earlierIds  copies replaced by earlier publishes, which links an older version lost may still point at
     * @param  array<string, list<int>>  $decided  live content the draft has a copy of or removed, which stays with the copy it replaces
     * @return array<string, list<int>> the content rows the draft brought itself, by reference name
     */
    public function onPublish(Model $draft, Model $live, array $earlierIds, array $decided): array
    {
        $brought = $this->contentOf($draft, [RecordKeys::of($draft)]);

        foreach (RecordReferences::for($draft::class, ReferenceKind::Content) as $reference) {
            if (! $this->rows->exists($reference)) {
                continue;
            }

            $rows = $this->rows->lockedRowsAt($reference, $live, $live->getKey())->whereNotIn($reference->rowKey, $decided[$reference->name()] ?? [])->get();
            $places = $reference->place === null ? $this->rows->uniqueKeys($reference) : [$reference->place];
            // What the draft removed stays removed, also when another release put its own copy of it live meanwhile.
            $removed = $reference->place === null && $rows->isNotEmpty() ? DB::table($reference->tableName())->whereIn($reference->rowKey, $decided[$reference->name()] ?? [])->get() : collect();
            $this->moveContent($reference, $draft, $live->getKey(), $rows, $places, $removed);
        }

        $this->moveLinks($draft, [RecordKeys::of($live)], $earlierIds);
        $this->takeTreePlace($draft, $live);

        return $brought;
    }

    /**
     * @param  list<Model>  $current  the copies that are live now, which the target replaces
     * @param  list<int>  $otherIds  every other copy of the record
     * @param  CopyContent|null  $content  what the target had when it was last live; null when an older version replaced it, which moved nothing
     */
    public function onRollback(Model $target, array $current, array $otherIds, ?CopyContent $content): void
    {
        $currentIds = array_map(RecordKeys::of(...), $current);

        foreach (RecordReferences::for($target::class, ReferenceKind::Content) as $reference) {
            if (! $content instanceof CopyContent || ! $this->rows->exists($reference)) {
                continue;
            }

            $uniqueKeys = $this->rows->uniqueKeys($reference);

            // What it passed on to later copies comes back to it, wherever that is now.
            foreach ([...$currentIds, ...$otherIds] as $fromId) {
                $this->moveContent($reference, $target, $fromId, $this->rows->lockedRowsAt($reference, $target, $fromId)->whereIn($reference->rowKey, $content->had[$reference->name()] ?? [])->get(), $uniqueKeys);
            }

            // What was added on the live site since then is part of no release, and stays live.
            foreach ($currentIds as $fromId) {
                $this->moveContent(
                    $reference,
                    $target,
                    $fromId,
                    $this->rows->lockedRowsAt($reference, $target, $fromId)->whereNotIn($reference->rowKey, $content->knownFor($reference))->get(),
                    $reference->place === null ? $uniqueKeys : [$reference->place],
                );
            }
        }

        $this->moveLinks($target, $currentIds, $otherIds);

        if ($current !== []) {
            $this->takeTreePlace($target, $current[0]);
        }
    }

    /**
     * Points every link at one copy.
     *
     * @param  list<int>  $liveIds  copies visitors see now: where the new copy has the same link already, theirs is the one kept
     * @param  list<int>  $lostIds  copies visitors stopped seeing: where the new copy has the same link already, theirs is removed
     */
    public function moveLinks(Model $to, array $liveIds, array $lostIds): int
    {
        $moved = 0;

        foreach (RecordReferences::for($to::class, ReferenceKind::Link) as $reference) {
            if (! $this->rows->exists($reference)) {
                continue;
            }

            foreach ($liveIds as $fromId) {
                $moved += $this->moveLink($reference, $to, $fromId, keepIncoming: true);
            }

            foreach ($lostIds as $fromId) {
                $moved += $this->moveLink($reference, $to, $fromId, keepIncoming: false);
            }
        }

        return $moved;
    }

    /**
     * Rewrites the ids kept in JSON columns, for every record of a release at
     * once: each column has to be searched, so it is searched only once.
     *
     * @param  array<class-string<Model>, array<int, int>>  $replaced  replaced id to new id
     */
    public function moveJson(array $replaced): int
    {
        $replaced = array_filter($replaced);

        if ($replaced === []) {
            return 0;
        }

        $byType = [];
        $byKey = [];

        foreach ($replaced as $modelClass => $ids) {
            foreach (RecordReferences::typesOf(new $modelClass) as $type) {
                $byType[$type] = $ids;
            }

            foreach ((WorkspaceRegistry::all()[$modelClass] ?? null)?->rule->jsonKeys ?? [] as $jsonKey) {
                $byKey[$jsonKey] = $ids;
            }
        }

        $moved = 0;

        foreach (RecordReferences::shared() as $reference) {
            if ($reference->kind !== ReferenceKind::Json || ! $this->rows->exists($reference)) {
                continue;
            }

            // `related` lists other records of the type the row itself is.
            $rowClass = $this->registeredClassFor($reference->tableName());
            $related = $rowClass === null ? [] : ($replaced[$rowClass] ?? []);
            $json = new JsonReferences($byType, [...$byKey, ...($related === [] ? [] : ['related' => $related])]);

            $oldIds = array_values(array_unique(array_merge(...array_map(array_keys(...), array_values($replaced)))));
            $changing = $this->rowsMentioning($reference, $oldIds)->lazyById(500)
                ->filter(static fn (stdClass $row): bool => $json->rewrite((string) $row->{$reference->idColumn}) !== null);

            foreach ($changing->chunk(500) as $found) {
                // The search read the column as it was when the publish began. Somebody may have saved a row since, and
                // writing the whole column back from that older text would undo their save. All of them are read again at
                // once, so the number of queries does not grow with the number of rows.
                $rows = DB::table($reference->tableName())->whereIn('id', $found->pluck('id')->all())->orderBy('id')->lockForUpdate()->get(['id', $reference->idColumn]);

                foreach ($rows as $row) {
                    $rewritten = $json->rewrite((string) $row->{$reference->idColumn});

                    if ($rewritten !== null) {
                        $this->update($reference, collect([$row]), $rewritten);
                        $moved++;
                    }
                }
            }
        }

        return $moved;
    }

    /**
     * Lets the packages that copied what belongs to a draft's rows finish that before the draft goes live. They may still be
     * at it, or have failed at the first attempt. One that cannot finish throws, and nothing is published.
     */
    public function finishCopies(Model $draft): void
    {
        foreach (RecordReferences::for($draft::class, ReferenceKind::Content) as $reference) {
            if (! $reference->isCopiedOnlyWhenHeard || ! $this->rows->exists($reference)) {
                continue;
            }

            $keys = $this->rows->rowKeys($this->rows->rowsAt($reference, $draft, $draft->getKey())->get([$reference->rowKey]), $reference);

            if ($keys !== []) {
                event('capell.references-publishing: ' . $reference->table, [$keys]);
            }
        }
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @param  list<list<string>>  $places  where a row the new copy has already keeps an incoming one out
     * @param  Collection<int, stdClass>  $removed  rows whose place the new copy gave up, which keep one out as well
     */
    private function moveContent(RecordReference $reference, Model $to, mixed $fromId, Collection $rows, array $places, Collection $removed = new Collection): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $taken = $this->rows->placesOf($this->rows->rowsAt($reference, $to, $to->getKey())->get()->merge($removed), $places, $reference);

        $this->update($reference, $rows->reject(fn (stdClass $row): bool => $this->rows->isTaken($row, $places, $taken, $reference)), $to->getKey(), $to, $fromId);
    }

    private function moveLink(RecordReference $reference, Model $to, int $fromId, bool $keepIncoming): int
    {
        $incoming = $this->rows->lockedRowsAt($reference, $to, $fromId)->get();

        if ($incoming->isEmpty()) {
            return 0;
        }

        $keys = $this->rows->uniqueKeys($reference);
        $present = $keys === [] ? collect() : $this->rows->rowsAt($reference, $to, $to->getKey())->get();
        $losing = $keepIncoming ? $present : $incoming;
        $taken = $this->rows->placesOf($keepIncoming ? $incoming : $present, $keys, $reference);
        $duplicates = $losing->filter(fn (stdClass $row): bool => $this->rows->isTaken($row, $keys, $taken, $reference));

        if ($duplicates->isNotEmpty()) {
            DB::table($reference->tableName())->whereIn($reference->rowKey, $this->rows->rowKeys($duplicates, $reference))->delete();
        }

        $moving = $keepIncoming ? $incoming : $incoming->reject(static fn (stdClass $row): bool => $duplicates->contains($row));
        $this->update($reference, $moving, $to->getKey(), $to, $fromId);

        return $moving->count();
    }

    /** @param  Collection<int, stdClass>  $rows */
    private function update(RecordReference $reference, Collection $rows, mixed $value, ?Model $to = null, mixed $fromId = null): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $table = $reference->tableName();
        $keys = $this->rows->rowKeys($rows, $reference);
        $rowClass = $this->registeredClassFor($table);
        $compared = array_filter(ComparedRows::ofTable($reference->table), static fn (RecordReference $content): bool => in_array($reference->idColumn, $content->comparedBy, true));
        $before = $rowClass === null && $compared === [] ? collect() : DB::table($table)->whereIn('id', $keys)->lockForUpdate()->get()->keyBy('id');

        ($to instanceof Model ? $this->rows->rowsAt($reference, $to, $fromId) : DB::table($table))
            ->whereIn($reference->rowKey, $keys)
            ->update([$reference->idColumn => $value]);

        // Nobody edited these rows, so a draft someone else has of one must not see a live change in it.
        if ($before->isNotEmpty()) {
            $forks = new WorkspaceForkRevisions($this->schema);

            foreach (DB::table($table)->whereIn('id', $keys)->get() as $row) {
                if ($rowClass !== null) {
                    $forks->followMovedReference($rowClass, (array) $before->get($row->id), (array) $row);
                }

                foreach ($compared as $content) {
                    $forks->followMovedContent($content, $before->get($row->id) ?? $row, $row);
                }
            }
        }

        // A plain name, so a package that caches these rows can listen without knowing this one.
        event('capell.references-moved: ' . $reference->table, [$keys]);
    }

    /**
     * The new copy takes the place in the tree of the one it replaces, unless it has another parent. The numbers are put
     * right once every record is switched, by {@see RecordTree::renumber()}.
     */
    private function takeTreePlace(Model $to, Model $from): void
    {
        if (! RecordTree::isTree($to::class)) {
            return;
        }

        RecordTree::waitForTurn($to::class);
        $places = DB::table($to->getTable())->whereIn('id', [$to->getKey(), $from->getKey()])->lockForUpdate()->get(['id', '_lft', '_rgt', 'depth', 'parent_id'])->keyBy('id');
        [$new, $old] = [$places->get(RecordKeys::of($to)), $places->get(RecordKeys::of($from))];

        if ($new === null || $old === null || RecordKeys::int($new->parent_id) !== RecordKeys::int($old->parent_id)) {
            return;
        }

        foreach ([[$new, $old], [$old, $new]] as [$row, $place]) {
            DB::table($to->getTable())->where('id', $row->id)->update(['_lft' => $place->_lft, '_rgt' => $place->_rgt, 'depth' => $place->depth]);
        }
    }

    /** @param  list<int>  $ids */
    private function rowsMentioning(RecordReference $reference, array $ids): Builder
    {
        $rows = DB::table($reference->tableName())->select(['id', $reference->idColumn])->whereNotNull($reference->idColumn);

        // The database searches a whole column for every id, so past a few it is quicker to read the column once.
        return count($ids) > self::SEARCHED_IDS ? $rows : $rows->where(static function (Builder $query) use ($reference, $ids): void {
            foreach ($ids as $id) {
                foreach ([':', ': ', '[', ',', ', ', '"'] as $before) {
                    $query->orWhere($reference->idColumn, 'like', '%' . $before . $id . '%');
                }
            }
        });
    }

    /** @return class-string<Model>|null */
    private function registeredClassFor(string $table): ?string
    {
        return array_find(WorkspaceRegistry::modelClasses(), static fn (string $modelClass): bool => (new $modelClass)->getTable() === $table);
    }

    /**
     * Rows with something of their own, such as an item with pictures, are only copied when their package is there to copy
     * that. An older version of it does not listen, and its rows go live with the record instead, as they always did.
     * Listening to every event, as an error tracker does, does not count.
     */
    private function isCopied(RecordReference $reference): bool
    {
        return $reference->isCopiedToDraft && (! $reference->isCopiedOnlyWhenHeard || isset(Event::getRawListeners()[self::COPIED . $reference->table]));
    }

    /** @return array<string, array<int, array{RecordReference, stdClass, int}>> each row that has a copy now, and the key of that copy */
    private function copyContent(Model $from, Model $to): array
    {
        $copied = [];

        foreach (RecordReferences::for($from::class, ReferenceKind::Content) as $reference) {
            if (! $this->isCopied($reference) || ! $this->rows->exists($reference)) {
                continue;
            }

            // Saving the draft may have written some of them already.
            $places = $this->rows->uniqueKeys($reference);
            $taken = $this->rows->placesOf($this->rows->rowsAt($reference, $to, $to->getKey())->get(), $places, $reference);
            $made = [];

            foreach ($this->rows->lockedRowsAt($reference, $from, $from->getKey())->get() as $row) {
                $key = (int) $row->{$reference->rowKey};
                $copyKey = $this->rows->keyAt($row, $places, $taken, $reference) ?? ($made[$key] = $this->insertCopy($reference, $row, $to));
                $copied[$reference->name()][$key] = [$reference, $row, $copyKey];
            }

            if ($made !== []) {
                // A plain name, so the package that owns these rows can copy what belongs to them without knowing this one.
                event(self::COPIED . $reference->table, [$made]);
            }
        }

        return $copied;
    }

    /** @return int the key of the copy */
    private function insertCopy(RecordReference $reference, stdClass $row, Model $draft): int
    {
        $values = [...(array) $row, $reference->idColumn => $draft->getKey()];
        $hasId = array_key_exists('id', $values);
        unset($values['id']);

        if (isset($values['uuid'])) {
            $values['uuid'] = (string) Str::uuid();
        }

        if ($hasId) {
            return DB::table($reference->tableName())->insertGetId($values);
        }

        DB::table($reference->tableName())->insert($values);

        return (int) $row->{$reference->rowKey};
    }
}
