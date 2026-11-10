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
        if (! Schema::hasTable(TableName::resolve('publishing_scheduler_events')) || Schema::hasColumn(TableName::resolve('publishing_scheduler_events'), 'next_attempt_at')) {
            return;
        }

        Schema::table(TableName::resolve('publishing_scheduler_events'), function (Blueprint $table): void {
            $table->timestamp('next_attempt_at')->nullable()->index()->after('last_failed_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(TableName::resolve('publishing_scheduler_events')) || ! Schema::hasColumn(TableName::resolve('publishing_scheduler_events'), 'next_attempt_at')) {
            return;
        }

        Schema::table(TableName::resolve('publishing_scheduler_events'), function (Blueprint $table): void {
            $table->dropColumn('next_attempt_at');
        });
    }
};
