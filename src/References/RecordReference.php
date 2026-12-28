<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\Core\Support\TableName;

/** One column that refers to a draftable record, and what happens to it. */
final readonly class RecordReference
{
    /**
     * @param  list<string>|null  $place  Content only: a copy with a row of its own in the same place keeps that one. An empty
     *                                    list makes all the rows one place; null compares the table's own unique key.
     * @param  string  $rowKey  the column that names a row
     * @param  bool  $isTreeParent  the column is the parent in a nested set, so the tree has to follow
     * @param  bool  $isCopiedToDraft  Content only: a draft starts with its own copy of these rows, so one it no longer has was removed by
     *                                 its author. Anything else a draft does not have was not touched, and goes with the record.
     * @param  bool  $isCopiedOnlyWhenHeard  copied only while the package that owns the rows listens, see {@see self::copiedToDraft()}
     * @param  array<string, int>  $keptAsideFrom  by column, the number from which a row is only kept aside, see {@see self::keptAsideFrom()}
     * @param  list<string>  $comparedBy  what an editor can change about a row a draft has a copy of, see {@see self::comparedBy()}
     */
    private function __construct(
        public string $table,
        public string $idColumn,
        public ?string $typeColumn,
        public ReferenceKind $kind,
        public ?array $place = null,
        public string $rowKey = 'id',
        public bool $isTreeParent = false,
        public string $why = '',
        public bool $isCopiedToDraft = false,
        public bool $isCopiedOnlyWhenHeard = false,
        public array $keptAsideFrom = [],
        public array $comparedBy = [],
    ) {}

    public static function link(string $table, string $morph): self
    {
        return new self($table, $morph . '_id', $morph . '_type', ReferenceKind::Link);
    }

    public static function linkColumn(string $table, string $column): self
    {
        return new self($table, $column, null, ReferenceKind::Link);
    }

    public static function treeParent(string $table): self
    {
        return new self($table, 'parent_id', null, ReferenceKind::Link, isTreeParent: true);
    }

    /** @param  list<string>|null  $place */
    public static function content(string $table, string $morph, ?array $place = [], string $rowKey = 'id'): self
    {
        return new self($table, $morph . '_id', $morph . '_type', ReferenceKind::Content, $place, $rowKey);
    }

    /** @param  list<string>|null  $place */
    public static function contentColumn(string $table, string $column, ?array $place = []): self
    {
        return new self($table, $column, null, ReferenceKind::Content, $place);
    }

    public static function json(string $table, string $column): self
    {
        return new self($table, $column, null, ReferenceKind::Json);
    }

    public static function stays(string $table, string $morph, string $why): self
    {
        return new self($table, $morph . '_id', $morph . '_type', ReferenceKind::Stays, why: $why);
    }

    public static function columnStays(string $table, string $column, string $why): self
    {
        return new self($table, $column, null, ReferenceKind::Stays, why: $why);
    }

    /**
     * For rows that are only a choice, such as a tag, or whose package copies what belongs to them when it hears
     * `capell.references-copied: {table}`, finishes that on `capell.references-publishing: {table}`, and removes it on
     * `capell.references-discarding: {table}`.
     *
     * @param  bool  $onlyWhenHeard  for rows that would lose something without that package: they are copied only while it listens
     */
    public function copiedToDraft(bool $onlyWhenHeard = false): self
    {
        return $this->with(isCopiedToDraft: true, isCopiedOnlyWhenHeard: $onlyWhenHeard);
    }

    /**
     * For rows that nobody sees for now and that got a number of their own from here up, only to tell them apart. That number is
     * no part of their place: two copies of a record can keep the same thing aside, and get it back in one place.
     */
    public function keptAsideFrom(string $column, int $number): self
    {
        return $this->with(keptAsideFrom: [...$this->keptAsideFrom, $column => $number]);
    }

    /**
     * For rows copied to a draft that have something to edit. Publishing the draft would replace what someone changed in
     * these columns on the live site since, or bring back a row they removed there, so it asks first.
     */
    public function comparedBy(string ...$columns): self
    {
        return $this->with(comparedBy: array_values($columns));
    }

    /** What a row has in a column, for telling whether two rows are in the same place. */
    public function placeValue(string $column, mixed $value): ?string
    {
        return match (true) {
            ! is_scalar($value) => null,
            isset($this->keptAsideFrom[$column]) && (int) $value >= $this->keptAsideFrom[$column] => 'kept aside',
            default => (string) $value,
        };
    }

    public function name(): string
    {
        return $this->table . '.' . $this->idColumn;
    }

    /** The table's name in this installation, which may carry a prefix. */
    public function tableName(): string
    {
        $configured = $this->table === 'taggables' ? config('tags.taggable.table_name') : null;

        return match (true) {
            is_string($configured) && $configured !== '' => $configured,
            in_array($this->table, ['media', 'taggables'], true) => TableName::external($this->table),
            default => TableName::resolve($this->table),
        };
    }

    /**
     * @param  array<string, int>|null  $keptAsideFrom
     * @param  list<string>|null  $comparedBy
     */
    private function with(?bool $isCopiedToDraft = null, ?bool $isCopiedOnlyWhenHeard = null, ?array $keptAsideFrom = null, ?array $comparedBy = null): self
    {
        return new self(
            $this->table,
            $this->idColumn,
            $this->typeColumn,
            $this->kind,
            $this->place,
            $this->rowKey,
            $this->isTreeParent,
            $this->why,
            $isCopiedToDraft ?? $this->isCopiedToDraft,
            $isCopiedOnlyWhenHeard ?? $this->isCopiedOnlyWhenHeard,
            $keptAsideFrom ?? $this->keptAsideFrom,
            $comparedBy ?? $this->comparedBy,
        );
    }
}
