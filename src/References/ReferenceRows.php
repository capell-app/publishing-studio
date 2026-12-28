<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\Support\TableColumnCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Reads the rows a {@see RecordReference} names, and tells which of them are in the same place. */
final readonly class ReferenceRows
{
    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    public function rowsAt(RecordReference $reference, Model $record, mixed ...$ids): Builder
    {
        return DB::table($reference->tableName())
            // Some keys are stored as text, and a number would not match those by index.
            ->whereIn($reference->idColumn, array_map(static fn (mixed $id): mixed => is_scalar($id) ? (string) $id : $id, $ids))
            ->when($reference->typeColumn !== null, static fn (Builder $query): Builder => $query->whereIn((string) $reference->typeColumn, RecordReferences::typesOf($record)));
    }

    /**
     * The same rows as they are now, and as they stay until the transaction ends. Its own view of the data can be older than
     * the last save.
     */
    public function lockedRowsAt(RecordReference $reference, Model $record, mixed ...$ids): Builder
    {
        return $this->rowsAt($reference, $record, ...$ids)->lockForUpdate();
    }

    /** @return list<list<string>> the other columns of each unique key the reference is part of */
    public function uniqueKeys(RecordReference $reference): array
    {
        return array_map(
            static fn (array $columns): array => array_values(array_diff($columns, [$reference->idColumn, $reference->typeColumn])),
            $this->schema->uniqueKeysWith($reference->tableName(), $reference->idColumn),
        );
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @param  list<list<string>>  $places
     * @return array<string, int> the key of the row in each place
     */
    public function placesOf(Collection $rows, array $places, RecordReference $reference): array
    {
        $taken = [];

        foreach ($rows as $row) {
            foreach ($places as $columns) {
                $taken[$this->place($row, $columns, $reference)] = (int) $row->{$reference->rowKey};
            }
        }

        return $taken;
    }

    /**
     * @param  list<list<string>>  $places
     * @param  array<string, int>  $taken
     */
    public function isTaken(stdClass $row, array $places, array $taken, RecordReference $reference): bool
    {
        return $this->keyAt($row, $places, $taken, $reference) !== null;
    }

    /**
     * @param  list<list<string>>  $places
     * @param  array<string, int>  $taken
     * @return int|null the key of the row that is where this one would go
     */
    public function keyAt(stdClass $row, array $places, array $taken, RecordReference $reference): ?int
    {
        foreach ($places as $columns) {
            $key = $taken[$this->place($row, $columns, $reference)] ?? null;

            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<int>
     */
    public function rowKeys(Collection $rows, RecordReference $reference): array
    {
        return array_values($rows->map(static fn (stdClass $row): int => (int) $row->{$reference->rowKey})->all());
    }

    public function exists(RecordReference $reference): bool
    {
        return $this->schema->hasColumn($reference->tableName(), $reference->idColumn);
    }

    /** @param  list<string>  $columns */
    private function place(stdClass $row, array $columns, RecordReference $reference): string
    {
        return json_encode([$columns, array_map(static fn (string $column): ?string => $reference->placeValue($column, $row->{$column} ?? null), $columns)], JSON_THROW_ON_ERROR);
    }
}
