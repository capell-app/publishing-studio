<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Capell\PublishingStudio\Support\LiveOwner;
use Capell\PublishingStudio\Support\RecordIdentity;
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
 *     The publisher does this itself once nothing conflicts, or once a person
 *     has agreed to replace what does.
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
    /** Columns through which a row belongs to a record: words, web addresses and attachments. */
    public const array OWNER_MORPHS = ['translatable', 'pageable', 'related'];

    public function __construct(
        private WorkspaceRegistry $registry = new WorkspaceRegistry,
        private WorkspaceForkRevisions $forkRevisions = new WorkspaceForkRevisions,
        private TableColumnCache $schema = new TableColumnCache,
        private LiveOwner $liveOwner = new LiveOwner,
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
            foreach ($this->forkRevisions->conflicts($workspace, $modelClass, $lockLive) as $uuid => $differs) {
                $report->addConflict($modelClass, (string) $uuid, $differs);
            }
        }

        return $report;
    }

    /**
     * What live says now for each conflict in the report, for a person to
     * agree to replace: {@see Publisher::publish()} accepts exactly this state.
     */
    public function liveState(RebaseReport $report, bool $lockLive = false): string
    {
        return $this->forkRevisions->liveState($report->conflicts(), $lockLive);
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
     * @param  array<class-string<Model>, array<array-key, string>>  $choices
     */
    public function resolve(Workspace $workspace, array $choices): void
    {
        $locks = RecordLocks::forWorkspace($workspace, $this->schema);

        DB::transaction(function () use ($locks, $workspace, $choices): void {
            $locks->take();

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
     * Move what a draft holds on its own for a record, such as words edited
     * inline, onto the row that is live now. Another workspace may have
     * published that record since, and the draft's row would otherwise go live
     * on a copy nobody sees. Call it after {@see self::analyse()} has passed:
     * words edited again since are kept in place of the earlier ones.
     */
    public function followLiveOwners(Workspace $workspace): void
    {
        foreach (array_keys($this->registry::all()) as $modelClass) {
            $model = new $modelClass;
            $table = $model->getTable();

            foreach (self::OWNER_MORPHS as $morph) {
                if (! $this->schema->hasTable($table)
                    || ! $this->tableHasColumn($table, $morph . '_type')
                    || ! $this->tableHasColumn($table, 'workspace_id')) {
                    continue;
                }

                foreach (DB::table($table)->where('workspace_id', $workspace->id)->get() as $row) {
                    $ownerType = $row->{$morph . '_type'};
                    $ownerKey = $row->{$morph . '_id'};
                    $liveKey = is_string($ownerType) ? $this->liveOwner->currentKey($ownerType, $ownerKey) : $ownerKey;

                    if ($liveKey === $ownerKey) {
                        continue;
                    }

                    $draftRow = DB::table($table)->where($model->getKeyName(), $row->{$model->getKeyName()});

                    if ($modelClass === Translation::class && DB::table($table)
                        ->where('workspace_id', $workspace->id)
                        ->where('translatable_type', $ownerType)
                        ->where('translatable_id', $liveKey)
                        ->where('language_id', $row->language_id)
                        ->exists()) {
                        $draftRow->delete();

                        continue;
                    }

                    $draftRow->update([$morph . '_id' => $liveKey]);
                }
            }
        }
    }

    /**
     * A soft delete would leave a workspace tombstone that publish carries
     * through as a deletion of the live row, so the copy is removed outright.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function takeLive(Workspace $workspace, string $modelClass, string $uuid): void
    {
        if (UpdateLiveRow::handles($modelClass)) {
            $this->dropUpdate($workspace, $modelClass, $uuid);

            return;
        }

        $table = (new $modelClass)->getTable();
        $identity = $modelClass === Translation::class
            ? array_combine(['translatable_type', 'translatable_id', 'language_id'], array_pad(explode(':', $uuid, 3), 3, ''))
            : ['uuid' => $uuid];

        if (isset($identity['uuid'])) {
            $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where($identity)->get()
                ->each(new MoveRecordReferences($this->schema)->discardCopied(...));
            $this->forkRevisions->forgetContent($workspace->id, $uuid);
        }

        DB::table($table)
            ->where('workspace_id', $workspace->id)
            ->where($identity)
            ->delete();

        if ($this->tableHasColumn($table, 'shadowed_by_workspace_id')) {
            if (isset($identity['translatable_id'])) {
                $identity['translatable_id'] = $this->liveOwner->currentKey($identity['translatable_type'], $identity['translatable_id']);
            }

            DB::table($table)
                ->where('workspace_id', 0)
                ->where($identity)
                ->where('shadowed_by_workspace_id', $workspace->id)
                ->update(['shadowed_by_workspace_id' => 0]);
        }

        $this->forkRevisions->forget($workspace, $modelClass, $uuid);
    }

    /** @param  class-string<Model>  $modelClass */
    private function dropUpdate(Workspace $workspace, string $modelClass, string $liveKey): void
    {
        $live = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereKey($liveKey)->first();

        foreach ($modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get() as $draft) {
            if ($live instanceof Model && new RecordIdentity($this->schema)->updatedBy($draft)?->is($live) === true) {
                new UpdateLiveRow($this->schema)->discard($draft, $live);
            }
        }

        DB::table((new $modelClass)->getTable())->where('workspace_id', 0)->where((new $modelClass)->getKeyName(), $liveKey)
            ->where('shadowed_by_workspace_id', $workspace->id)->update(['shadowed_by_workspace_id' => 0]);
        $this->forkRevisions->forget($workspace, $modelClass, $liveKey);
    }

    private function tableHasColumn(string $table, string $column): bool
    {
        return $this->schema->hasColumn($table, $column);
    }
}
