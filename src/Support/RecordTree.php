<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\RecordReferences;
use Capell\PublishingStudio\References\ReferenceKind;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the nested set of pages and sections right for drafts and replaced copies as well as live rows. It writes to the
 * table: a model's own tree methods see only the rows of the open workspace, and saving models here would announce
 * edits that nobody made.
 */
final readonly class RecordTree
{
    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /** @param  class-string<Model>  $modelClass */
    public static function isTree(string $modelClass): bool
    {
        return array_any(RecordReferences::for($modelClass, ReferenceKind::Link), static fn (RecordReference $reference): bool => $reference->isTreeParent);
    }

    /**
     * Pages of every site share one tree, and so do sections. Both wait for the same turn, so whoever changes a place
     * waits until the change before is committed.
     * Call it first in the transaction: asked for later, it could wait for somebody who waits for a page held here.
     *
     * @param  class-string<Model>  $modelClass
     */
    public static function waitForTurn(string $modelClass): void
    {
        // An older Core has no turns to wait for.
        if ((is_a($modelClass, Page::class, true) || self::isTree($modelClass)) && class_exists(PageTreeLock::class)) {
            PageTreeLock::run(DB::connection(), static fn (): bool => true);
        }
    }

    /** The parent the record has now, which the change waited for may have given it. Call it when the record is locked. */
    public static function takeOverParent(Model $record): void
    {
        if (! self::isTree($record::class) || ! array_key_exists('parent_id', $record->getAttributes()) || $record->isDirty('parent_id')) {
            return;
        }

        $now = DB::table($record->getTable())->where('id', $record->getKey())->lockForUpdate()->first(['parent_id']);

        if ($now !== null) {
            $record->setRawAttributes([...$record->getAttributes(), 'parent_id' => $now->parent_id]);
            $record->syncOriginalAttribute('parent_id');
        }
    }

    /** Files a new draft last under a parent. Copying a record leaves its parent behind, and the draft would move it to the top. */
    public function file(Model $draft, mixed $parentId): void
    {
        $parentId = RecordKeys::int($parentId);
        $table = $draft->getTable();

        if ($parentId === 0 || $parentId === RecordKeys::of($draft) || ! self::isTree($draft::class) || RecordKeys::int(DB::table($table)->where('id', $draft->getKey())->value('parent_id')) === $parentId) {
            return;
        }

        self::waitForTurn($draft::class);
        // A plain read could still answer from before the change this one waited for.
        $parent = DB::table($table)
            ->where('id', $parentId)
            // A page belongs only beneath a page of its own site, and Core would not find it anywhere else.
            ->when($draft instanceof Page, static fn (Builder $query): Builder => $query->where('site_id', $draft->getAttribute('site_id')))
            ->lockForUpdate()
            ->first(['_rgt', 'depth']);

        if ($parent === null) {
            return;
        }

        new WorkspaceForkRevisions($this->schema)->forgetTreePlaces($draft::class);
        $end = RecordKeys::int($parent->_rgt);
        DB::table($table)->where('_lft', '>=', $end)->increment('_lft', 2);
        DB::table($table)->where('_rgt', '>=', $end)->increment('_rgt', 2);
        $place = ['parent_id' => $parentId, '_lft' => $end, '_rgt' => $end + 1, 'depth' => RecordKeys::int($parent->depth) + 1];
        DB::table($table)->where('id', $draft->getKey())->update($place);

        $draft->setRawAttributes([...$draft->getAttributes(), ...$place]);
        $draft->syncOriginalAttributes(array_keys($place));
    }

    /**
     * Numbers the whole tree again from each row's parent, keeping the order of brothers and sisters.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function renumber(string $modelClass): void
    {
        if (is_a($modelClass, Page::class, true) && class_exists(RepairPageTreeAction::class)) {
            // Core places a page only beneath a page of its own site.
            self::waitForTurn($modelClass);
            new WorkspaceForkRevisions($this->schema)->forgetTreePlaces($modelClass);
            RepairPageTreeAction::run(DB::connection());

            return;
        }

        self::waitForTurn($modelClass);
        $table = (new $modelClass)->getTable();
        // A plain read could still answer from before the change this one waited for.
        $rows = DB::table($table)->orderBy('_lft')->orderBy('id')->lockForUpdate()->get(['id', 'parent_id', '_lft', '_rgt', 'depth'])->keyBy('id');
        $children = [];

        foreach ($rows as $id => $row) {
            // A row whose parent is gone is numbered at the top.
            $children[$rows->has(RecordKeys::int($row->parent_id)) ? RecordKeys::int($row->parent_id) : 0][] = (int) $id;
        }

        $numbered = [];
        $next = 1;
        $this->number(0, 0, $children, $numbered, $next);

        // What is left is in a loop of parents, which no walk from the top reaches.
        foreach (array_keys($rows->all()) as $id) {
            if (! isset($numbered[$id])) {
                $children[0] = [(int) $id];
                $this->number(0, 0, $children, $numbered, $next);
            }
        }

        foreach ($rows as $id => $row) {
            if ($numbered[$id] === [RecordKeys::int($row->_lft), RecordKeys::int($row->_rgt), RecordKeys::int($row->depth)]) {
                unset($numbered[$id]);
            }
        }

        if ($numbered !== []) {
            new WorkspaceForkRevisions($this->schema)->forgetTreePlaces($modelClass);
        }

        foreach (array_chunk($numbered, 500, preserve_keys: true) as $places) {
            $case = static function (int $column) use ($places): Expression {
                $sql = 'case id ' . implode(' ', array_map(static fn (int $id, array $place): string => sprintf('when %d then %d', $id, $place[$column]), array_keys($places), $places)) . ' end';

                // @phpstan-ignore argument.type (it holds whole numbers only)
                return DB::raw($sql);
            };

            DB::table($table)->whereIn('id', array_keys($places))->update(['_lft' => $case(0), '_rgt' => $case(1), 'depth' => $case(2)]);
        }
    }

    /**
     * @param  array<int, list<int>>  $children
     * @param  array<int, array{int, int, int}>  $numbered
     */
    private function number(int $parentId, int $depth, array $children, array &$numbered, int &$next): void
    {
        foreach ($children[$parentId] ?? [] as $id) {
            if (isset($numbered[$id])) {
                continue;
            }

            $left = $next++;
            $numbered[$id] = [$left, 0, $depth];
            $this->number($id, $depth + 1, $children, $numbered, $next);
            $numbered[$id] = [$left, $next++, $depth];
        }
    }
}
