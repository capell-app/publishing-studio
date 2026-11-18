<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review assignments were a second approval model that nothing in the publish flow read: a
 * workspace is approved through its approval levels. Decided assignments on workspaces that are
 * no longer in review are kept as approval history before the table is dropped. Assignments on a
 * workspace still in review are not converted, because an approval row there would count towards
 * the levels the current round still needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $assignments = TableName::resolve('workspace_review_assignments');

        if (! Schema::hasTable($assignments)) {
            return;
        }

        $approvals = TableName::resolve('workspace_approvals');
        $workspaces = TableName::resolve('workspaces');

        if (Schema::hasTable($approvals) && Schema::hasTable($workspaces)) {
            DB::table($assignments)
                ->join($workspaces, $workspaces . '.id', '=', $assignments . '.workspace_id')
                ->whereNotNull($assignments . '.decision')
                ->whereNotNull($assignments . '.reviewer_type')
                ->whereNotNull($assignments . '.reviewer_id')
                ->where($workspaces . '.status', '!=', 'in_review')
                ->select($assignments . '.*')
                ->orderBy($assignments . '.id')
                ->each(function (object $assignment) use ($approvals): void {
                    $exists = DB::table($approvals)
                        ->where('workspace_id', $assignment->workspace_id)
                        ->where('actionable_type', $assignment->reviewer_type)
                        ->where('actionable_id', $assignment->reviewer_id)
                        ->where('action', $assignment->decision)
                        ->exists();

                    if ($exists || ! in_array($assignment->decision, ['approved', 'rejected'], true)) {
                        return;
                    }

                    DB::table($approvals)->insert([
                        'workspace_id' => $assignment->workspace_id,
                        'actionable_type' => $assignment->reviewer_type,
                        'actionable_id' => $assignment->reviewer_id,
                        'level' => 1,
                        'action' => $assignment->decision,
                        'notes' => $assignment->notes,
                        'created_at' => $assignment->decided_at ?? $assignment->updated_at,
                        'updated_at' => $assignment->decided_at ?? $assignment->updated_at,
                    ]);
                });
        }

        Schema::dropIfExists($assignments);
    }

    public function down(): void
    {
        // Assignments are not restored: the approval model never read them.
    }
};
