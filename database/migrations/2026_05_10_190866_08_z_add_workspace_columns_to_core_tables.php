<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tablesToUpdate = [
        'pages',
        'navigations',
        'sites',
        'site_domains',
        'blueprints',
        'themes',
        'layouts',
        'languages',
        'translations',
        'page_urls',
        'asset_attachments',
    ];

    public function up(): void
    {
        foreach (array_map(TableName::resolve(...), $this->tablesToUpdate) as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            // capell-security-scan: dynamic-table the table comes from this migration's list of tables that gain workspace columns
            Schema::table($table, function (Blueprint $configurator): void {
                if (! Schema::hasColumn($configurator->getTable(), 'workspace_id')) {
                    $configurator->unsignedBigInteger('workspace_id')->default(0)->index();
                }

                if (! Schema::hasColumn($configurator->getTable(), 'shadowed_by_workspace_id')) {
                    $configurator->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
                }
            });
        }

        // The translations table has a unique constraint on (language_id, translatable_type,
        // translatable_id). Workspace-scoped clones share the same translatable_id as their
        // live counterpart, so workspace_id must be part of the key to avoid conflicts.
        if (Schema::hasTable(TableName::resolve('translations'))) {
            Schema::table(TableName::resolve('translations'), function (Blueprint $configurator): void {
                $configurator->index('language_id', TableName::namedIndex('translations', 'translations_language_id_index'));
                $configurator->dropUnique(TableName::namedIndex('translations', 'translations_key_unique'));
                $configurator->unique(
                    ['language_id', 'translatable_type', 'translatable_id', 'workspace_id'],
                    TableName::namedIndex('translations', 'translations_workspace_key_unique'),
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(TableName::resolve('translations'))) {
            Schema::table(TableName::resolve('translations'), function (Blueprint $configurator): void {
                $configurator->dropUnique(TableName::namedIndex('translations', 'translations_workspace_key_unique'));
                $configurator->unique(
                    ['language_id', 'translatable_type', 'translatable_id'],
                    TableName::namedIndex('translations', 'translations_key_unique'),
                );
            });
        }

        foreach (array_map(TableName::resolve(...), $this->tablesToUpdate) as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            // capell-security-scan: dynamic-table the table comes from this migration's list of tables that gain workspace columns
            Schema::table($table, function (Blueprint $configurator): void {
                if (Schema::hasColumn($configurator->getTable(), 'workspace_id')) {
                    // Index naming convention: {table_name}_{column_name}_index
                    $configurator->dropIndex([sprintf('%s_workspace_id_index', $configurator->getTable())]);
                    $configurator->dropColumn('workspace_id');
                }

                if (Schema::hasColumn($configurator->getTable(), 'shadowed_by_workspace_id')) {
                    // Index naming convention: {table_name}_{column_name}_index
                    $configurator->dropIndex([sprintf('%s_shadowed_by_workspace_id_index', $configurator->getTable())]);
                    $configurator->dropColumn('shadowed_by_workspace_id');
                }
            });
        }
    }
};
