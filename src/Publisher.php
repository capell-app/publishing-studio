<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Actions\ClearStoredPagesForPublishedRowsAction;
use Capell\PublishingStudio\Actions\InvalidatePublishedWorkspaceFrontendCacheAction;
use Capell\PublishingStudio\Actions\RecordPublishedPageVersionsAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Checks\PublishCheckPipeline;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceEventDispatcher;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordLocks;
use Capell\PublishingStudio\References\SwitchLiveCopy;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Capell\PublishingStudio\Support\ManifestIds;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Carbon\CarbonImmutable;
use Closure;
use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use Throwable;

/**
 * Atomically publishes a workspace into a new live Version.
 *
 * Steps, all inside a single DB transaction:
 *
 *   1. Assert the workspace is approved, not stale, and that no live row it
 *      replaces was edited after the workspace forked it.
 *   2. Collect every workspace-scoped record across registered draftable models.
 *   3. URL collision precheck against live page_urls.
 *   4. For each workspace row that replaces a live one, point what refers to
 *      the live row at the workspace row ({@see SwitchLiveCopy}), then delete
 *      the live row. Models without `uuid` replace the live row
 *      that shares their registered natural key; when none is registered,
 *      nothing live is deleted and the workspace row simply becomes live.
 *   5. Flip `workspace_id` from the workspace's id to 0 on every remaining
 *      workspace record, making them live.
 *   6. Create a new Version row, set is_live, demote the previous live.
 *   7. Update the workspace status to Published.
 *
 * On any exception the transaction rolls back and no live data has changed.
 */
class Publisher
{
    /**
     * Polymorphic owner columns through which a published row belongs to a
     * page: translations, page URLs and layout widgets, asset attachments.
     */
    private const array PAGE_OWNER_MORPHS = ['translatable', 'pageable', 'related'];

    private readonly TableColumnCache $schema;

    public function __construct(private readonly WorkspaceRegistry $registry = new WorkspaceRegistry)
    {
        $this->schema = new TableColumnCache;
    }

    /**
     * @param  string|null  $replaceLiveState  The live state ({@see Rebaser::liveState()}) of the conflicts a person reviewed and
     *                                         agreed to replace. Any live change made after that review still stops the publish.
     */
    public function publish(
        Workspace $workspace,
        ?Authenticatable $publishedBy = null,
        ?string $versionName = null,
        ?string $notes = null,
        bool $makeLive = true,
        bool $bypassWindow = false,
        bool $bypassChecks = false,
        ?string $replaceLiveState = null,
    ): Version {
        if ($workspace->status !== WorkspaceStatusEnum::Approved
            && $workspace->status !== WorkspaceStatusEnum::Scheduled) {
            throw new LogicException(sprintf(
                'Workspace #%d must be approved before publish. Current status: %s.',
                $workspace->id,
                $workspace->status->value,
            ));
        }

        if ($workspace->embargo_until !== null && $workspace->embargo_until->isFuture()) {
            throw new EmbargoActiveException($workspace, $workspace->embargo_until);
        }

        if ($publishedBy instanceof Authenticatable) {
            $this->askAboutTheRecords($workspace, $publishedBy);
        }

        if (! $bypassChecks) {
            $pipeline = resolve(PublishCheckPipeline::class);
            $checkResults = $pipeline->run($workspace);
            throw_if($pipeline->hasBlockingErrors($checkResults), PublishBlockedByChecksException::class, $checkResults);
        }

        /** @var WorkspaceEventDispatcher $dispatcher */
        $dispatcher = resolve(WorkspaceEventDispatcher::class);

        // Dispatch beforePublish event
        throw_unless($dispatcher->beforePublish($workspace), Exception::class, 'Publish prevented by subscriber');

        if (! $bypassWindow) {
            $windowGuard = new ReleaseWindowGuard;
            if (! $windowGuard->isOpen()) {
                throw new ReleaseWindowClosedException($workspace, $windowGuard->nextOpensAt());
            }
        }

        $currentLive = Version::currentLive();
        $previousStatus = $workspace->status;

        $publishedModelIds = [];
        $replacedModelIds = [];
        // Publishing takes the pages out of the workspace, and the people of these sites are told afterwards.
        $siteIds = $workspace->pageSiteIds();

        $this->warmSchemaCache();
        $this->finishCopies($workspace);
        $locks = RecordLocks::forWorkspace($workspace, $this->schema);

        // Asked before the transaction: MySQL shows it the data as it was at its first read, which must come after the wait.
        $changesATree = array_any(
            $this->registry::modelClasses(),
            fn (string $modelClass): bool => RecordTree::isTree($modelClass)
                && $this->tableExists(new $modelClass()->getTable())
                && $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->toBase()->exists(),
        );

        // Named here and not written inside the arrow functions below: those copy their variables, and the two lists would stay empty.
        $release = function () use ($changesATree, $locks, $workspace, $publishedBy, $versionName, $notes, $makeLive, $currentLive, $replaceLiveState, &$publishedModelIds, &$replacedModelIds): Version {
            if ($changesATree) {
                RecordTree::waitForTurn(Page::class);
            }

            $lockedLiveId = $this->lockCurrentLiveVersionId();

            throw_if($lockedLiveId !== ($currentLive instanceof Version ? $currentLive->id : null), StaleWorkspaceException::class, $workspace, (int) $lockedLiveId);

            $locks->take();

            // Live may have moved on since this draft was started, by another
            // workspace publishing or by a direct edit. That only matters where
            // it touched the draft's own records: compare each live row with its
            // fork baseline, holding the rows locked until the flip commits.
            $rebaser = new Rebaser($this->registry, new WorkspaceForkRevisions($this->schema), $this->schema);
            $liveEditConflicts = $rebaser->analyse($workspace, lockLive: true);
            $isAgreed = $replaceLiveState !== null && $liveEditConflicts->hasConflicts()
                && hash_equals($rebaser->liveState($liveEditConflicts, lockLive: true), $replaceLiveState);

            throw_if($liveEditConflicts->hasConflicts() && ! $isAgreed, LiveEditConflictException::class, $workspace, $lockedLiveId, $liveEditConflicts->conflicts(), $liveEditConflicts->differences());

            // Nothing conflicts, or the person agreed to replace what does: the draft now builds on current live.
            $rebaser->followLiveOwners($workspace);

            if ($lockedLiveId !== null) {
                $workspace->base_version_id = $lockedLiveId;
            }

            $workspace->status = WorkspaceStatusEnum::Publishing;
            $workspace->save();

            if ($makeLive) {
                $this->assertNoUrlCollisions($workspace);
            }

            if ($makeLive && $currentLive instanceof Version) {
                $this->keepWhatIsLive($currentLive);
            }

            $manifest = [];
            $pendingRevisions = [];
            $identity = new RecordIdentity($this->schema);
            $switch = new SwitchLiveCopy($this->schema);
            $switch->startPublishing($workspace->id);

            foreach ($this->registry::all() as $modelClass => $registeredDraftable) {
                $modelInstance = new $modelClass;
                $table = $modelInstance->getTable();

                if (! $this->tableExists($table)) {
                    continue;
                }

                if (! $this->tableHasColumn($table, 'workspace_id')) {
                    continue;
                }

                $hasUuid = in_array('uuid', $modelInstance->getFillable(), true)
                    || $this->tableHasColumn($table, 'uuid');

                $workspaceRows = $modelClass::query()
                    ->withoutGlobalScopes()
                    ->where('workspace_id', $workspace->id)
                    ->get();

                // Every published row, not only pages: a translation, URL or
                // media row changes the public page that owns it.
                if ($makeLive) {
                    $publishedModelIds[$modelClass] = array_merge(
                        $publishedModelIds[$modelClass] ?? [],
                        array_map(intval(...), $workspaceRows->modelKeys()),
                    );
                }

                foreach ($workspaceRows as $workspaceRow) {
                    $registeredDraftable->finalizeOnPublish($workspaceRow);
                    $liveRow = null;
                    $beforePayload = null;

                    if ($makeLive && UpdateLiveRow::handles($modelClass) && ($workspaceRow->getAttributes()['deleted_at'] ?? null) === null) {
                        $liveRow = $identity->updatedBy($workspaceRow, lock: true);
                    }

                    if ($liveRow instanceof Model) {
                        $liveId = RecordKeys::of($liveRow);
                        $beforePayload = RecordPublishingRevisionAction::payloadFor($liveRow);
                        new UpdateLiveRow($this->schema)->publish($workspaceRow, $liveRow);
                        $publishedModelIds[$modelClass] = [...array_diff($publishedModelIds[$modelClass] ?? [], [RecordKeys::of($workspaceRow)]), $liveId];
                        $replacedModelIds[$modelClass][] = $liveId;
                        $pendingRevisions[] = [
                            'revisionable_type' => $modelClass,
                            'revisionable_id' => $liveId,
                            'revisionable_uuid' => $this->revisionableUuidFor($liveRow),
                            'before_payload' => $beforePayload,
                            'after_payload' => $this->publishedPayloadFor($liveRow),
                        ];

                        continue;
                    }

                    if ($hasUuid) {
                        $liveRow = $identity->replacedBy($workspaceRow);

                        $beforePayload = $liveRow instanceof Model
                            ? RecordPublishingRevisionAction::payloadFor($liveRow)
                            : null;

                        if ($makeLive && $liveRow instanceof Model) {
                            $switch->publish($workspaceRow, $liveRow);

                            if (($liveRow->getAttributes()['deleted_at'] ?? null) === null) {
                                $modelClass::query()->withoutGlobalScopes()->whereKey($liveRow->getKey())->delete();
                            }
                        }
                    }

                    if (! $hasUuid && $registeredDraftable->naturalKey !== []) {
                        [$liveRow, $beforePayload] = $this->replaceNaturalKeyCounterpart($workspaceRow, $registeredDraftable->naturalKey, $makeLive, $switch);
                    }

                    // Stored pages were recorded against the live row this publish replaces.
                    $replacedId = $makeLive ? $liveRow?->getKey() : null;

                    if (is_numeric($replacedId)) {
                        $replacedModelIds[$modelClass][] = (int) $replacedId;
                    }

                    $pendingRevisions[] = [
                        'revisionable_type' => $modelClass,
                        'revisionable_id' => (int) $workspaceRow->getKey(),
                        'revisionable_uuid' => $this->revisionableUuidFor($workspaceRow),
                        'before_payload' => $beforePayload,
                        'after_payload' => $this->publishedPayloadFor($workspaceRow),
                    ];
                }

                if ($makeLive) {
                    $modelClass::query()
                        ->withoutGlobalScopes()
                        ->where('workspace_id', $workspace->id)
                        ->update(['workspace_id' => 0]);

                    if ($this->tableHasColumn($table, 'shadowed_by_workspace_id')) {
                        // Historical predecessors can be restored by a later rollback.
                        // Their completed workspace must no longer block new drafts.
                        $modelClass::query()
                            ->withoutGlobalScopes()
                            ->where('shadowed_by_workspace_id', $workspace->id)
                            ->update(['shadowed_by_workspace_id' => 0]);
                    }
                }

                $manifest[$modelClass] = ManifestIds::encode($workspaceRows->modelKeys());
            }

            $content = $switch->finish();

            // Read once everything is settled: a page's publish also takes addresses off live, after the addresses had their turn.
            if ($makeLive) {
                foreach (array_keys($manifest) as $modelClass) {
                    $manifest[$modelClass] = ManifestIds::encode($this->liveIds($modelClass));
                }
            }

            $manifest = [...$manifest, ...$content];

            if ($makeLive) {
                RecordPublishedPageVersionsAction::run(
                    $this->publishedPageUuids($pendingRevisions),
                    $versionName ?? $workspace->name,
                );
            }

            if ($makeLive && $currentLive instanceof Version) {
                $currentLive->is_live = false;
                $currentLive->save();
            }

            $newVersion = Version::query()->create([
                'uuid' => (string) Str::uuid(),
                'number' => $this->nextVersionNumber(),
                'name' => $versionName ?? $workspace->name,
                'notes' => $notes,
                'is_live' => $makeLive,
                'manifest' => $manifest,
                'source_workspace_id' => $workspace->id,
                'published_by_type' => $publishedBy?->getMorphClass(),
                'published_by_id' => $publishedBy?->getKey(),
                'published_at' => now(),
            ]);

            foreach ($pendingRevisions as $pendingRevision) {
                RecordPublishingRevisionAction::run(
                    revisionableType: $pendingRevision['revisionable_type'],
                    revisionableId: $pendingRevision['revisionable_id'],
                    revisionableUuid: $pendingRevision['revisionable_uuid'],
                    eventType: PublishingRevisionEventEnum::Published,
                    beforePayload: $pendingRevision['before_payload'],
                    afterPayload: $pendingRevision['after_payload'],
                    workspace: $workspace,
                    version: $newVersion,
                    actor: $publishedBy,
                    notes: $notes,
                );
            }

            $workspace->status = WorkspaceStatusEnum::Published;
            $workspace->published_at = CarbonImmutable::now();
            $workspace->save();

            if ($makeLive) {
                new WorkspaceForkRevisions()->forgetWorkspace($workspace);
            }

            return $newVersion;
        };

        // Two releases at the same moment can wait for each other. The database then ends one of them, and nothing of it is kept.
        $version = $this->sayingOnlyWhatIsTrue($workspace, fn (): Version => RecordInUseException::unlessBusy(fn (): Version => DB::transaction($release), 'busy_publishing'));

        // Dispatch afterPublish event
        $dispatcher->afterPublish($workspace);

        InvalidatePublishedWorkspaceFrontendCacheAction::run($publishedModelIds, array_merge_recursive($publishedModelIds, $replacedModelIds));
        ClearStoredPagesForPublishedRowsAction::run($replacedModelIds, $publishedModelIds);

        event(new WorkspaceStateChanged($workspace, $previousStatus, $workspace->status, WorkspaceTransitionEnum::Published->value, $publishedBy, $notes, $siteIds));

        return $version;
    }

    /**
     * Execute the full publish pipeline inside a transaction that is always
     * rolled back. Returns a {@see DryRunReport} describing what would
     * happen: whether the workspace is stale, the rebase conflict set, URL
     * collisions, and per-model row counts. Any exception raised during the
     * simulated publish is captured on the report rather than surfacing.
     */
    public function dryRun(Workspace $workspace, bool $bypassWindow = false): DryRunReport
    {
        $rebaseReport = new Rebaser($this->registry, new WorkspaceForkRevisions($this->schema), $this->schema)->analyse($workspace);
        $collisions = $this->detectUrlCollisions($workspace);
        $rowCounts = $this->countWorkspaceRows($workspace);
        $checkPipeline = resolve(PublishCheckPipeline::class);
        $checkResults = $checkPipeline->run($workspace);

        if ($workspace->status !== WorkspaceStatusEnum::Approved
            && $workspace->status !== WorkspaceStatusEnum::Scheduled) {
            return new DryRunReport(
                workspace: $workspace,
                wouldPublish: false,
                rebaseReport: $rebaseReport,
                collisions: $collisions,
                rowCounts: $rowCounts,
                failure: new LogicException(sprintf(
                    'Workspace #%d is not approved (current status: %s).',
                    $workspace->id,
                    $workspace->status->value,
                )),
                checkResults: $checkResults,
            );
        }

        $failure = null;
        $wouldPublish = false;

        try {
            DB::transaction(function () use ($workspace, $bypassWindow, &$wouldPublish): void {
                // Nothing changes in the end, so nobody may be told that something did: stored pages would be cleared for nothing.
                Model::withoutEvents(fn (): Version => $this->publish($workspace, bypassWindow: $bypassWindow, bypassChecks: true));

                $wouldPublish = true;

                throw new DryRunRollback;
            });
        } catch (DryRunRollback) {
            // Intentional rollback — everything the simulated publish did is
            // now undone and $wouldPublish reflects that the pipeline ran
            // to completion.
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        return new DryRunReport(
            workspace: $workspace,
            wouldPublish: $wouldPublish,
            rebaseReport: $rebaseReport,
            collisions: $collisions,
            rowCounts: $rowCounts,
            failure: $failure,
            checkResults: $checkResults,
        );
    }

    /**
     * Return the list of page_urls rows that would collide with existing live
     * rows if the workspace's workspace_id columns were flipped to 0. A
     * collision is any (site_id, language_id, url) tuple that exists in both
     * live (excluding the rows we're about to delete) AND the workspace.
     *
     * A release asks with a lock. Inside a transaction MySQL otherwise answers from the moment the transaction first
     * read anything, and misses an address another page took since. Whoever wants the address next waits for the release.
     *
     * @return array<int, array{site_id: int, language_id: int, url: string}>
     */
    public function detectUrlCollisions(Workspace $workspace, bool $lock = false): array
    {
        if (! $this->tableHasColumn(TableName::resolve('page_urls'), 'workspace_id')) {
            return [];
        }

        return DB::table(TableName::resolve('page_urls') . ' as workspace_urls')
            ->join(TableName::resolve('page_urls') . ' as live_urls', function (JoinClause $join): void {
                $join->on('live_urls.site_id', '=', 'workspace_urls.site_id')
                    ->on('live_urls.language_id', '=', 'workspace_urls.language_id')
                    ->on('live_urls.url', '=', 'workspace_urls.url')
                    ->where('live_urls.workspace_id', 0)
                    ->whereNull('live_urls.deleted_at');
            })
            ->where('workspace_urls.workspace_id', $workspace->id)
            ->whereNull('workspace_urls.deleted_at')
            // A live address this workspace shadows is replaced by the
            // workspace's own copy of it, so the two never meet.
            ->when(
                $this->tableHasColumn(TableName::resolve('page_urls'), 'shadowed_by_workspace_id'),
                static fn (Builder $query): Builder => $query->where('live_urls.shadowed_by_workspace_id', '!=', $workspace->id),
            )
            ->where(function (Builder $query): void {
                $query->whereNull('workspace_urls.pageable_type')
                    ->orWhereNull('workspace_urls.pageable_id')
                    ->orWhereColumn('live_urls.pageable_type', '!=', 'workspace_urls.pageable_type')
                    ->orWhereColumn('live_urls.pageable_id', '!=', 'workspace_urls.pageable_id');
            })
            // The page itself: its live row is another one than the workspace's copy. An address it got since the copy was
            // made is its own, and publishing replaces it.
            ->whereNotExists(static fn (Builder $query): Builder => $query->from(TableName::resolve('pages') . ' as copies')
                ->join(TableName::resolve('pages') . ' as live_pages', 'live_pages.uuid', '=', 'copies.uuid')
                ->where('workspace_urls.pageable_type', (new Page)->getMorphClass())
                ->whereColumn('live_urls.pageable_type', 'workspace_urls.pageable_type')
                ->whereColumn('copies.id', 'workspace_urls.pageable_id')
                ->where('copies.workspace_id', $workspace->id)
                ->whereColumn('live_pages.id', 'live_urls.pageable_id')
                ->where('live_pages.workspace_id', 0))
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->get(['workspace_urls.site_id', 'workspace_urls.language_id', 'workspace_urls.url'])
            ->map(static fn (object $collision): array => [
                'site_id' => (int) $collision->site_id,
                'language_id' => (int) $collision->language_id,
                'url' => (string) $collision->url,
            ])
            // Not DISTINCT in the query: PostgreSQL cannot lock what it has made distinct.
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Acquire a row-level lock on the current live version (if any) for the
     * duration of the publish transaction.
     */
    protected function lockCurrentLiveVersionId(): ?int
    {
        $query = Version::query()->where('is_live', true)->lockForUpdate();

        $id = $query->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Allocate the next Version number while holding a lock on the highest
     * existing row, so two publishes that find no live Version still cannot
     * take the same number. Must run inside the publish transaction.
     */
    protected function nextVersionNumber(): int
    {
        $highest = Version::query()->orderByDesc('number')->lockForUpdate()->toBase()->value('number');

        return ((int) $highest) + 1;
    }

    /**
     * A record can ask more than the right to publish this workspace, as one that other sites show does. Its policy says so
     * in `publishDrafts`, which gets all its drafts at once and names those that hold the workspace up.
     *
     * @throws PublishBlockedByChecksException
     */
    private function askAboutTheRecords(Workspace $workspace, Authenticatable $publishedBy): void
    {
        $refused = [];

        foreach ($this->registry::modelClasses() as $modelClass) {
            $policy = Gate::getPolicyFor($modelClass);

            if (! is_object($policy) || ! method_exists($policy, 'publishDrafts') || ! $this->tableExists(new $modelClass()->getTable())) {
                continue;
            }

            $drafts = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get();
            $answer = $drafts->isEmpty() ? null : Gate::forUser($publishedBy)->inspect('publishDrafts', [$modelClass, $drafts]);

            if ($answer?->denied() === true) {
                $refused[] = $answer->message() ?? (string) __('capell-publishing-studio::scheduler.blockers.not_published');
            }
        }

        throw_if($refused !== [], PublishBlockedByChecksException::class, [
            new PublishCheckResult('rights-to-records', (string) __('capell-publishing-studio::scheduler.blockers.not_published'), PublishCheckSeverity::Error, $refused),
        ]);
    }

    /**
     * The database can also refuse something after the release was kept, such as work that waits for the commit. The
     * release is live then, and saying that nothing was published would be untrue, so the database's own error goes on.
     *
     * @param  Closure(): Version  $release
     */
    private function sayingOnlyWhatIsTrue(Workspace $workspace, Closure $release): Version
    {
        $status = $workspace->status;
        $publishedAt = $workspace->published_at;

        try {
            return $release();
        } catch (RecordInUseException $recordInUseException) {
            $failure = $recordInUseException->getPrevious();

            if ($failure instanceof PDOException && $this->isPublishedInTheDatabase($workspace)) {
                throw $failure;
            }

            // Nothing was kept, so the workspace in memory says so too, and whoever shows it next offers Publish again.
            $workspace->forceFill(['status' => $status, 'published_at' => $publishedAt])->syncOriginalAttributes(['status', 'published_at']);

            // The person is told in words, so without this nobody would learn how often it happens.
            report($recordInUseException);

            throw $recordInUseException;
        }
    }

    private function isPublishedInTheDatabase(Workspace $workspace): bool
    {
        try {
            return $workspace->fresh()?->status === WorkspaceStatusEnum::Published;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The baseline release starts empty, and people add content on the live
     * site between releases. Listing it all in the release being replaced is
     * what lets a rollback to that release bring it back.
     */
    private function keepWhatIsLive(Version $currentLive): void
    {
        $manifest = $currentLive->manifest;

        foreach (array_keys($this->registry::all()) as $modelClass) {
            if ($this->tableHasColumn((new $modelClass)->getTable(), 'workspace_id')) {
                $manifest[$modelClass] = ManifestIds::encode([...$currentLive->manifestIdsFor($modelClass), ...$this->liveIds($modelClass)]);
            }
        }

        $currentLive->manifest = $manifest;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<int>
     */
    private function liveIds(string $modelClass): array
    {
        $model = new $modelClass;

        return RecordKeys::all($modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0)
            ->when($this->tableHasColumn($model->getTable(), 'deleted_at'), static fn ($query) => $query->whereNull('deleted_at'))
            ->pluck($model->getKeyName()));
    }

    private function assertNoUrlCollisions(Workspace $workspace): void
    {
        $collisions = $this->detectUrlCollisions($workspace, lock: true);

        throw_if($collisions !== [], UrlCollisionException::class, $workspace, $collisions);
    }

    /**
     * @return array<class-string<Model>, int>
     */
    private function countWorkspaceRows(Workspace $workspace): array
    {
        $counts = [];

        foreach (array_keys($this->registry::all()) as $modelClass) {
            $table = (new $modelClass)->getTable();

            if (! $this->tableExists($table)) {
                continue;
            }

            $count = $modelClass::query()
                ->withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)
                ->count();

            if ($count > 0) {
                $counts[$modelClass] = $count;
            }
        }

        return $counts;
    }

    /**
     * A model without a uuid (translations) is matched to its live row by a
     * unique key that includes workspace_id. The live row must leave that key
     * before the flip or the flip violates it, and a soft-deleted row still
     * holds the key, so it is removed outright. Its state is kept as the
     * publish revision's before payload. Returns the replaced row and that
     * payload.
     *
     * @param  list<string>  $naturalKey
     * @return array{0: Model|null, 1: array<string, mixed>|null}
     */
    private function replaceNaturalKeyCounterpart(Model $workspaceRow, array $naturalKey, bool $makeLive, SwitchLiveCopy $switch): array
    {
        $query = $workspaceRow::query()->withoutGlobalScopes()->where('workspace_id', 0);

        foreach ($naturalKey as $column) {
            $query->where($column, $workspaceRow->getAttribute($column));
        }

        $liveRow = (clone $query)
            ->when($this->tableHasColumn($workspaceRow->getTable(), 'deleted_at'), fn ($builder) => $builder->whereNull('deleted_at'))
            ->first();
        $beforePayload = $liveRow instanceof Model ? RecordPublishingRevisionAction::payloadFor($liveRow) : null;

        if ($makeLive) {
            if ($liveRow instanceof Model) {
                $switch->publish($workspaceRow, $liveRow);
            }

            DB::table($workspaceRow->getTable())
                ->whereIn($workspaceRow->getKeyName(), (clone $query)->pluck($workspaceRow->getKeyName()))
                ->delete();
        }

        return [$liveRow, $beforePayload];
    }

    private function tableHasColumn(string $table, string $column): bool
    {
        return $this->schema->hasColumn($table, $column);
    }

    private function tableExists(string $table): bool
    {
        return $this->schema->hasTable($table);
    }

    /** Before the transaction, because it can mean copying files, and nobody should wait for those. */
    private function finishCopies(Workspace $workspace): void
    {
        $references = new MoveRecordReferences($this->schema);

        foreach ($this->registry::modelClasses() as $modelClass) {
            if ($this->tableExists(new $modelClass()->getTable()) && $this->tableHasColumn(new $modelClass()->getTable(), 'workspace_id')) {
                $modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get()->each($references->finishCopies(...));
            }
        }
    }

    /**
     * Discards what an earlier publish learned and reads the schema of every registered table
     * once, before the live version row is locked.
     */
    private function warmSchemaCache(): void
    {
        $this->schema->reset();

        foreach (array_keys($this->registry::all()) as $modelClass) {
            $this->schema->warm(new $modelClass()->getTable());
        }

        $this->schema->warm(TableName::resolve('page_urls'));
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedPayloadFor(Model $record): array
    {
        $payload = RecordPublishingRevisionAction::payloadFor($record);
        $payload['workspace_id'] = 0;

        return $payload;
    }

    private function revisionableUuidFor(Model $record): ?string
    {
        $attributes = $record->getAttributes();
        $uuid = $attributes['uuid'] ?? null;

        if ($uuid !== null && $uuid !== '') {
            return (string) $uuid;
        }

        $key = $record->getKey();

        return $key === null ? null : (string) $key;
    }

    /**
     * Pages whose content this publish changed: published page rows, plus the
     * page that owns any other published row (translations, URLs, layout
     * widgets, asset attachments), since those publishes change the page
     * without touching its own row. Both the before and after payloads are
     * read, so removing a page-owned row also counts.
     *
     * @param  list<array{revisionable_type: class-string<Model>, revisionable_id: int, revisionable_uuid: string|null, before_payload: array<mixed>|null, after_payload: array<string, mixed>}>  $pendingRevisions
     * @return list<string>
     */
    private function publishedPageUuids(array $pendingRevisions): array
    {
        $uuids = [];
        $pageIds = [];
        $pageMorph = new Page()->getMorphClass();

        foreach ($pendingRevisions as $pendingRevision) {
            if (is_a($pendingRevision['revisionable_type'], Page::class, true)) {
                if (is_string($pendingRevision['revisionable_uuid'])) {
                    $uuids[] = $pendingRevision['revisionable_uuid'];
                }

                continue;
            }

            foreach ([$pendingRevision['after_payload'], $pendingRevision['before_payload'] ?? []] as $payload) {
                foreach (self::PAGE_OWNER_MORPHS as $morph) {
                    if (($payload[$morph . '_type'] ?? null) !== $pageMorph) {
                        continue;
                    }

                    $owner = $payload[$morph . '_id'] ?? null;

                    if (is_int($owner) || (is_string($owner) && ctype_digit($owner))) {
                        $pageIds[] = (int) $owner;
                    } elseif (is_string($owner) && $owner !== '') {
                        $uuids[] = $owner;
                    }
                }
            }
        }

        if ($pageIds !== []) {
            $uuids = [
                ...$uuids,
                ...Page::query()->withoutGlobalScopes()->whereKey(array_unique($pageIds))->get(['id', 'uuid'])
                    ->map(static fn (Page $page): ?string => $page->uuid)
                    ->filter(static fn (?string $uuid): bool => $uuid !== null && $uuid !== '')
                    ->values()
                    ->all(),
            ];
        }

        return array_values(array_unique($uuids));
    }
}
