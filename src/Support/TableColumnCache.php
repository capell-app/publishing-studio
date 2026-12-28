<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Support\Facades\DB;

/**
 * Remembers which tables and columns exist for the length of one publish. Each schema check is
 * an information_schema query on MariaDB, and a publish asks the same questions for every
 * registered draftable while it holds the live version row lock, so they are read once.
 */
final class TableColumnCache
{
    /** @var array<string, list<string>|null> */
    private array $columns = [];

    /** @var array<string, list<list<string>>> */
    private array $uniqueKeys = [];

    public function hasTable(string $table): bool
    {
        return $this->columnsFor($table) !== null;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), $this->columnsFor($table) ?? [], true);
    }

    /** @return list<list<string>> the columns of each unique key that includes this one */
    public function uniqueKeysWith(string $table, string $column): array
    {
        $this->uniqueKeys[$table] ??= array_values(array_map(
            static fn (array $index): array => array_values($index['columns']),
            array_filter(DB::getSchemaBuilder()->getIndexes($table), static fn (array $index): bool => $index['unique']),
        ));

        return array_values(array_filter($this->uniqueKeys[$table], static fn (array $columns): bool => in_array($column, $columns, true)));
    }

    /**
     * Forgets everything remembered so the next question reads the live schema again.
     */
    public function reset(): void
    {
        $this->columns = [];
        $this->uniqueKeys = [];
    }

    /**
     * Reads the table now, so a later question inside a transaction costs nothing.
     */
    public function warm(string $table): void
    {
        $this->columnsFor($table);
    }

    /**
     * @return list<string>|null
     */
    private function columnsFor(string $table): ?array
    {
        if (! array_key_exists($table, $this->columns)) {
            $schema = DB::getSchemaBuilder();

            $this->columns[$table] = $schema->hasTable($table)
                ? array_map(strtolower(...), $schema->getColumnListing($table))
                : null;
        }

        return $this->columns[$table];
    }
}
