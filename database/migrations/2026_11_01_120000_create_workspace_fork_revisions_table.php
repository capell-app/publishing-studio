<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records the state of each live row at the moment a workspace forked it, so
 * publishing can tell whether live changed underneath the workspace. Rows
 * forked before this table existed have no record; the conflict detector
 * falls back to comparing live `updated_at` with the fork's own `created_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (TableName::existsAndIsOwned('workspace_fork_revisions', basename(__FILE__, '.php'))) {
            return;
        }

        Schema::create(TableName::resolve('workspace_fork_revisions'), function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained(TableName::resolve('workspaces'))->cascadeOnDelete();
            $table->string('draftable_type');
            $table->string('draftable_uuid');
            $table->string('live_key');
            $table->char('fingerprint', 64);
            $table->timestamp('live_updated_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'draftable_type', 'draftable_uuid'], TableName::namedIndex('workspace_fork_revisions', 'workspace_fork_revisions_identity_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('workspace_fork_revisions'));
    }
};
