<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Exceptions\UnsupportedDatabaseDriver;
use Capell\Core\Facades\CapellDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use LogicException;

/**
 * Global query scope applied to every model using {@see BelongsToWorkspace}.
 *
 * Behavior:
 *  - When {@see WorkspaceContext::current()} is `null` → filter to live rows
 *    only (`workspace_id = 0`). The live read path is a single-column indexed
 *    predicate: the hot path frontend visitors hit stays fast.
 *  - When a workspace is active → return the workspace's own rows PLUS any
 *    live rows that are NOT shadowed by a row inside this workspace. The
 *    `shadowed_by_workspace_id` flag is maintained on live rows by the
 *    observers on copy-on-write, so no UNION / no sub-select is required —
 *    the two predicates are each covered by an index.
 *
 * Rationale: frontend performance is the primary concern. Keeping live reads
 * to a single indexed predicate and admin reads to two indexed predicates
 * (both on the same table, OR'd) is materially cheaper than UNION / window
 * functions that would be needed to "prefer workspace row if it exists".
 *
 * @implements Scope<Model>
 */
final class WorkspaceContextScope implements Scope
{
    /**
     * @var array<string, array{
     *     identity: string,
     *     entries: array<string, array{workspace_id: bool, shadowed_by_workspace_id: bool}>
     * }>
     */
    private static array $workspaceColumnCache = [];

    public static function flushWorkspaceColumnCache(): void
    {
        self::$workspaceColumnCache = [];
    }

    public function apply(Builder $builder, Model $model): void
    {
        // A builder's `from` can be re-pointed away from the model's own table
        // (aliases, morph resolution, table-per-context setups). The workspace
        // predicate has to describe the table the query actually reads, or it
        // emits a column the queried relation does not have.
        $from = $builder->getQuery()->from;

        // A derived source is represented by an Expression and has no safe
        // schema table or qualifier to which this scope can be applied. Do not
        // fall back to the model table: that would either reference a relation
        // absent from the query or silently bypass workspace isolation.
        throw_unless(is_string($from) && $from !== '', LogicException::class, 'WorkspaceContextScope cannot apply to a derived query source.');

        $queryTable = $from;

        $workspaceColumns = $this->workspaceColumns($model, $queryTable);

        if (! $workspaceColumns['workspace_id'] && ! $workspaceColumns['shadowed_by_workspace_id']) {
            return;
        }

        throw_if(
            ! $workspaceColumns['workspace_id'] || ! $workspaceColumns['shadowed_by_workspace_id'],
            LogicException::class,
            'WorkspaceContextScope cannot apply to a table with incomplete workspace columns.',
        );

        $activeWorkspaceId = WorkspaceContext::currentId();
        $qualifier = $this->qualifierFor($queryTable);
        $workspaceColumn = $qualifier . '.workspace_id';
        $shadowedColumn = $qualifier . '.shadowed_by_workspace_id';

        if ($activeWorkspaceId === null) {
            $builder->where($workspaceColumn, 0);

            return;
        }

        $builder->where(
            static function (Builder $inner) use ($workspaceColumn, $shadowedColumn, $activeWorkspaceId): void {
                // The workspace's own edited rows.
                $inner->where($workspaceColumn, $activeWorkspaceId)
                    // ...plus live rows that this workspace has not shadowed.
                    ->orWhere(
                        static function (Builder $liveBranch) use ($workspaceColumn, $shadowedColumn, $activeWorkspaceId): void {
                            $liveBranch->where($workspaceColumn, 0)
                                ->where($shadowedColumn, '!=', $activeWorkspaceId);
                        },
                    );
            },
        );
    }

    /**
     * @return array{workspace_id: bool, shadowed_by_workspace_id: bool}
     */
    private function workspaceColumns(Model $model, string $queryTable): array
    {
        $connection = $model->getConnection();
        $schemaTable = $this->schemaTableFor($model, $queryTable);
        $schema = $connection->getSchemaBuilder();
        $connectionName = (string) ($connection->getName() ?? 'default');
        $connectionIdentity = $this->connectionIdentity($connection);
        $connectionCache = self::$workspaceColumnCache[$connectionName] ?? null;

        if ($connectionCache === null || $connectionCache['identity'] !== $connectionIdentity) {
            $connectionCache = [
                'identity' => $connectionIdentity,
                'entries' => [],
            ];
        }

        $cacheKey = serialize([
            $this->databaseFamily($connection),
            $connection->getDatabaseName(),
            $connection->getTablePrefix(),
            $schemaTable,
            $connection->getConfig('schema'),
            $connection->getConfig('search_path'),
            $schema->getCurrentSchemaListing(),
        ]);

        if (array_key_exists($cacheKey, $connectionCache['entries'])) {
            return $connectionCache['entries'][$cacheKey];
        }

        $columns = array_map(strtolower(...), $schema->getColumnListing($schemaTable));
        $workspaceColumns = [
            'workspace_id' => in_array('workspace_id', $columns, true),
            'shadowed_by_workspace_id' => in_array('shadowed_by_workspace_id', $columns, true),
        ];

        $connectionCache['entries'][$cacheKey] = $workspaceColumns;
        self::$workspaceColumnCache[$connectionName] = $connectionCache;

        return $workspaceColumns;
    }

    private function connectionIdentity(Connection $connection): string
    {
        return serialize([
            'connection' => spl_object_id($connection),
            'pdo' => spl_object_id($connection->getPdo()),
            'driver' => $this->databaseFamily($connection),
            'host' => $connection->getConfig('host'),
            'port' => $connection->getConfig('port'),
            'unix_socket' => $connection->getConfig('unix_socket'),
            'path' => $connection->getConfig('path'),
        ]);
    }

    private function databaseFamily(Connection $connection): string
    {
        try {
            return CapellDatabase::for($connection)->family()->value;
        } catch (UnsupportedDatabaseDriver) {
            // This scope only uses the family in a schema-cache identity. A
            // standalone package test may not boot Core's platform registry;
            // retain a stable identity without turning that harness omission
            // into a database-driver decision.
            $driver = $connection->getConfig('driver');

            return is_string($driver) ? strtolower(trim($driver)) : '';
        }
    }

    private function schemaTableFor(Model $model, string $table): string
    {
        if (str_starts_with($table, 'laravel_reserved_')) {
            $modelClass = $model::class;

            return (new $modelClass)->getTable();
        }

        if (str_contains(strtolower($table), ' as ')) {
            $parts = preg_split('/\s+as\s+/i', $table);

            return trim((string) ($parts[0] ?? $table));
        }

        return $table;
    }

    private function qualifierFor(string $queryTable): string
    {
        if (str_contains(strtolower($queryTable), ' as ')) {
            $parts = preg_split('/\s+as\s+/i', $queryTable);

            return trim((string) ($parts[1] ?? $queryTable));
        }

        return $queryTable;
    }
}
