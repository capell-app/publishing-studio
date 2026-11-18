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

    public function hasTable(string $table): bool
    {
        return $this->columnsFor($table) !== null;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), $this->columnsFor($table) ?? [], true);
    }

    /**
     * Forgets everything remembered so the next question reads the live schema again.
     */
    public function reset(): void
    {
        $this->columns = [];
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
