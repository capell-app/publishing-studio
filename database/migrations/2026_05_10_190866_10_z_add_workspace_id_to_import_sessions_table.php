<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve('import_sessions'))) {
            return;
        }

        if (! Schema::hasColumn(TableName::resolve('import_sessions'), 'workspace_id')) {
            Schema::table(TableName::resolve('import_sessions'), function (Blueprint $table): void {
                $table->unsignedBigInteger('workspace_id')->nullable()->after('id');
                $table->foreign('workspace_id')->references('id')->on(TableName::resolve('workspaces'))->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(TableName::resolve('import_sessions'))) {
            return;
        }

        if (Schema::hasColumn(TableName::resolve('import_sessions'), 'workspace_id')) {
            Schema::table(TableName::resolve('import_sessions'), function (Blueprint $table): void {
                $table->dropForeign(['workspace_id']);
                $table->dropColumn('workspace_id');
            });
        }
    }
};
