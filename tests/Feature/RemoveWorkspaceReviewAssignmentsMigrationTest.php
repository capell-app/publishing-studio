<?php

declare(strict_types=1);

use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function createLegacyReviewAssignmentsTable(): void
{
    Schema::dropIfExists('workspace_review_assignments');
    Schema::create('workspace_review_assignments', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->index();
        $table->nullableMorphs('reviewer');
        $table->string('required_for')->default('any');
        $table->string('decision')->nullable();
        $table->text('notes')->nullable();
        $table->timestamp('decided_at')->nullable();
        $table->timestamps();
    });
}

function runRemoveWorkspaceReviewAssignmentsMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_11_14_120000_remove_workspace_review_assignments.php';
    $migration->up();
}

it('keeps decided assignments on finished workspaces as approval history and drops the table', function (): void {
    createLegacyReviewAssignmentsTable();
    $reviewer = $this->createUser();
    $published = Workspace::factory()->published()->create();
    $inReview = Workspace::factory()->inReview()->create();
    $decidedAt = now()->subDay()->startOfSecond();

    DB::table('workspace_review_assignments')->insert([
        ['workspace_id' => $published->id, 'reviewer_type' => $reviewer->getMorphClass(), 'reviewer_id' => $reviewer->id, 'decision' => 'approved', 'notes' => 'Looks right', 'decided_at' => $decidedAt, 'created_at' => $decidedAt, 'updated_at' => $decidedAt],
        // Undecided, unassigned and in-review rows carry no history to keep.
        ['workspace_id' => $published->id, 'reviewer_type' => $reviewer->getMorphClass(), 'reviewer_id' => $reviewer->id, 'decision' => null, 'notes' => null, 'decided_at' => null, 'created_at' => $decidedAt, 'updated_at' => $decidedAt],
        ['workspace_id' => $published->id, 'reviewer_type' => null, 'reviewer_id' => null, 'decision' => 'approved', 'notes' => null, 'decided_at' => $decidedAt, 'created_at' => $decidedAt, 'updated_at' => $decidedAt],
        ['workspace_id' => $inReview->id, 'reviewer_type' => $reviewer->getMorphClass(), 'reviewer_id' => $reviewer->id, 'decision' => 'approved', 'notes' => null, 'decided_at' => $decidedAt, 'created_at' => $decidedAt, 'updated_at' => $decidedAt],
    ]);

    runRemoveWorkspaceReviewAssignmentsMigration();

    $history = WorkspaceApproval::query()->where('workspace_id', $published->id)->get();
    $entry = $history->firstOrFail();

    expect(Schema::hasTable('workspace_review_assignments'))->toBeFalse()
        ->and($history)->toHaveCount(1)
        ->and($entry->action)->toBe(WorkspaceApprovalActionEnum::Approved)
        ->and($entry->actionable_id)->toBe($reviewer->id)
        ->and($entry->notes)->toBe('Looks right')
        // An approval row on a workspace still in review would count towards the levels the round needs.
        ->and(WorkspaceApproval::query()->where('workspace_id', $inReview->id)->count())->toBe(0);
});

it('is safe to run again once the table has gone', function (): void {
    Schema::dropIfExists('workspace_review_assignments');

    runRemoveWorkspaceReviewAssignmentsMigration();
    runRemoveWorkspaceReviewAssignmentsMigration();

    expect(Schema::hasTable('workspace_review_assignments'))->toBeFalse();
});
