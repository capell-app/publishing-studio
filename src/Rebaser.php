<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Re-aligns a workspace with the current live state.
 *
 * A workspace becomes stale whenever *another* workspace publishes while
 * this one is still open, and its rows conflict whenever their live
 * counterpart changes after the fork, by any route (a direct live edit
 * creates no Version, so the version pointer alone cannot see it). Rebasing:
 *
 *  1. Fast-forwards `base_version_id` to point at the current live version.
 *  2. Returns a diagnostic report of records whose live counterpart has
 *     changed since the workspace forked, judged per row against the
 *     baseline recorded at fork time ({@see WorkspaceForkRevisions}).
 *
 * The rebaser does NOT automatically merge field changes — that's a UI-level
 * decision. Its job is to surface the set of possibly-conflicting records so
 * the editor can keep, rebase, or re-edit each one via the Filament diff view.
 */
final readonly class Rebaser
{
    public function __construct(
        private WorkspaceRegistry $registry = new WorkspaceRegistry,
        private WorkspaceForkRevisions $forkRevisions = new WorkspaceForkRevisions,
        private TableColumnCache $schema = new TableColumnCache,
    ) {}

    /**
     * Produce a diagnostic report for the workspace against current live.
     */
    public function analyse(Workspace $workspace, bool $lockLive = false): RebaseReport
    {
        $currentLive = Version::currentLive();
        $report = new RebaseReport(
            workspace: $workspace,
            currentLiveVersionId: $currentLive?->id,
            conflicts: [],
        );

        foreach (array_keys($this->registry::all()) as $modelClass) {
            foreach ($this->forkRevisions->conflictingUuids($workspace, $modelClass, $lockLive) as $uuid) {
                $report->addConflict($modelClass, $uuid);
            }
        }

        return $report;
    }

    /**
     * Apply reviewer-chosen resolutions for the uuids surfaced by
     * {@see self::analyse()}. Choice values:
     *
     *   - `keep-mine` — leave the workspace-scoped row in place and accept
     *     the current live row as the new fork baseline, so publishing
     *     deliberately replaces the reviewed live change.
     *   - `take-live` — permanently discard the workspace copy so live
     *     shines through, and release the live row's shadow.
     *
     * After applying choices the caller is expected to re-run
     * {@see self::analyse()} to confirm a clean state and then
     * {@see self::fastForward()} to move the base pointer.
     *
     * @param  array<class-string<Model>, array<string, string>>  $choices
     */
    public function resolve(Workspace $workspace, array $choices): void
    {
        DB::transaction(function () use ($workspace, $choices): void {
            foreach ($choices as $modelClass => $perUuid) {
                foreach ($perUuid as $uuid => $choice) {
                    if ($choice === 'keep-mine') {
                        $this->forkRevisions->rebaseline($workspace, $modelClass, (string) $uuid);

                        continue;
                    }

                    if ($choice === 'take-live') {
                        $this->takeLive($workspace, $modelClass, (string) $uuid);

                        continue;
                    }

                    throw new InvalidArgumentException(sprintf(
                        'Unknown rebase choice "%s" for %s:%s. Expected "keep-mine" or "take-live".',
                        $choice,
                        $modelClass,
                        $uuid,
                    ));
                }
            }
        });
    }

    /**
     * Fast-forward the workspace's base_version_id to current live. Safe to
     * call after the editor has resolved conflicts via the UI; does not
     * itself mutate any draftable records.
     */
    public function fastForward(Workspace $workspace): Workspace
    {
        $currentLive = Version::currentLive();

        if ($currentLive instanceof Version) {
            $workspace->base_version_id = $currentLive->id;
            $workspace->save();
        }

        return $workspace;
    }

    /**
     * A soft delete would leave a workspace tombstone that publish carries
     * through as a deletion of the live row, so the copy is removed outright.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function takeLive(Workspace $workspace, string $modelClass, string $uuid): void
    {
        $table = (new $modelClass)->getTable();

        DB::table($table)
            ->where('workspace_id', $workspace->id)
            ->where('uuid', $uuid)
            ->delete();

        if ($this->tableHasColumn($table, 'shadowed_by_workspace_id')) {
            DB::table($table)
                ->where('workspace_id', 0)
                ->where('uuid', $uuid)
                ->where('shadowed_by_workspace_id', $workspace->id)
                ->update(['shadowed_by_workspace_id' => 0]);
        }

        $this->forkRevisions->forget($workspace, $modelClass, $uuid);
    }

    private function tableHasColumn(string $table, string $column): bool
    {
        return $this->schema->hasColumn($table, $column);
    }
}
