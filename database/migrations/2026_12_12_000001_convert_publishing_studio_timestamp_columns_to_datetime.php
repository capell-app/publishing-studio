<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        // Newly named connections initialise their schema grammar lazily.
        $connection->getSchemaBuilder();
        if (! $connection->getSchemaGrammar() instanceof MySqlGrammar) {
            return;
        }

        foreach ([
            'publishing_scheduler_events' => 'scheduled_for',
        ] as $table => $name) {
            $this->convertToDateTime($this->tableName($table), $name, $connection);
        }
    }

    /**
     * @migration-forward-only Narrowing DATETIME back to TIMESTAMP would cut off dates past 2038.
     */
    public function down(): void {}

    /**
     * A TIMESTAMP column stops at 2038. Converting under the connection's own session time zone keeps every value
     * as the application has been reading it, and an install whose column is already DATETIME is left alone.
     */
    private function convertToDateTime(string $table, string $column, Connection $connection): void
    {
        /** @var list<object{name: string, type: string, nullable: string, default: ?string, comment: string, extra: string}> $columns */
        $columns = $connection->selectFromWriteConnection(
            $connection->getSchemaGrammar()->compileColumns(
                $connection->getDatabaseName(),
                $connection->getTablePrefix() . $table,
            ),
        );

        foreach ($columns as $metadata) {
            if ($metadata->name !== $column || preg_match('/^timestamp(?:\(([0-6])\))?$/i', $metadata->type, $type) !== 1) {
                continue;
            }

            // Redefining the column without a default also drops the CURRENT_TIMESTAMP default and any ON UPDATE
            // clause a legacy server added, which a fresh install never has.
            $connection->getSchemaBuilder()->table($table, function (Blueprint $blueprint) use ($column, $metadata, $type): void {
                $blueprint->dateTime($column, isset($type[1]) ? (int) $type[1] : 0)
                    ->nullable($metadata->nullable === 'YES')
                    ->comment($metadata->comment)
                    ->change();
            });
        }
    }

    // Frozen here so a published repair remains independent of package code.
    private function tableName(string $base): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $base) !== 1) {
            throw new InvalidArgumentException('Invalid base table name: ' . $base);
        }

        $aliases = Config::get('capell.database.table_aliases', []);
        $alias = is_array($aliases) ? ($aliases[$base] ?? null) : null;
        if ($alias !== null && ! is_string($alias)) {
            throw new RuntimeException('Invalid database table alias for ' . $base);
        }

        $prefix = Config::get('capell.database.table_prefix', '');
        if (! is_string($prefix)) {
            throw new RuntimeException('Invalid database table prefix: capell.database.table_prefix must be a string.');
        }

        $name = $alias ?? $prefix . $base;
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $name) !== 1) {
            throw new RuntimeException('Invalid database table name: ' . $name);
        }

        return $name;
    }
};
