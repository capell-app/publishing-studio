<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @contract-migration-approved Expands token storage for encrypted values. */
    public function up(): void
    {
        $table = TableName::resolve('preview_links');

        // MySQL rejects a unique index on a TEXT column; lookups use token_hash from the next migration.
        if (Schema::hasIndex($table, ['token'], 'unique')) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropUnique(['token']);
            });
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->text('token')->change();
        });
    }

    public function down(): void
    {
        Schema::table(TableName::resolve('preview_links'), function (Blueprint $table): void {
            $table->string('token', 64)->unique()->change();
        });
    }
};
