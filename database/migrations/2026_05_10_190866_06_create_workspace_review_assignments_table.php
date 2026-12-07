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
        Schema::create(TableName::resolve('workspace_review_assignments'), function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id')->index();
            $table->nullableMorphs('reviewer', TableName::index('workspace_review_assignments', ['reviewer_type', 'reviewer_id'], 'index'));
            $table->string('required_for')->default('any');
            $table->string('decision')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(
                ['reviewer_type', 'reviewer_id', 'decision'],
                TableName::namedIndex('workspace_review_assignments', 'workspace_review_reviewer_decision_index'),
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('workspace_review_assignments'));
    }
};
