<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026_07_12_000000 first widened `token` to TEXT without dropping its unique index. MariaDB and
 * PostgreSQL accepted that, so installs that already ran it still carry the index, while a new
 * install (whose 2026_07_12_000000 now drops it) and MySQL do not. Lookups use the unique
 * `token_hash`, so the stale index only makes the schemas differ and slows writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('preview_links');

        if (! Schema::hasTable($table) || ! Schema::hasIndex($table, ['token'], 'unique')) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->dropUnique(['token']);
        });
    }

    /**
     * @migration-forward-only A unique index on the TEXT token cannot be rebuilt on MySQL, and lookups use token_hash.
     */
    public function down(): void {}
};
