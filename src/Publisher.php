<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Actions\InvalidatePublishedWorkspaceFrontendCacheAction;
use Capell\PublishingStudio\Actions\RecordPublishedPageVersionsAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Checks\PublishCheckPipeline;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceEventDispatcher;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\ManifestIds;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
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
 *   4. Delete the live rows that share a `uuid` with workspace rows (drafts
 *      that are replacing live). Models without `uuid` replace the live row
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

    public function publish(
        Workspace $workspace,
        ?Authenticatable $publishedBy = null,
        ?string $versionName = null,
        ?string $notes = null,
        bool $makeLive = true,
        bool $bypassWindow = false,
        bool $bypassChecks = false,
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
        if ($currentLive instanceof Version
            && $workspace->base_version_id !== null
            && $workspace->base_version_id < $currentLive->id) {
            throw new StaleWorkspaceException($workspace, $currentLive->id);
        }

        $previousStatus = $workspace->status;

        $publishedModelIds = [];

        $this->warmSchemaCache();

        $version = DB::transaction(function () use ($workspace, $publishedBy, $versionName, $notes, $makeLive, $currentLive, &$publishedModelIds): Version {
            $lockedLiveId = $this->lockCurrentLiveVersionId();

            throw_if($lockedLiveId !== ($currentLive instanceof Version ? $currentLive->id : null), StaleWorkspaceException::class, $workspace, (int) $lockedLiveId);

            throw_if($workspace->base_version_id !== null
                && $lockedLiveId !== null
                && $workspace->base_version_id < $lockedLiveId, StaleWorkspaceException::class, $workspace, $lockedLiveId);

            // Direct live edits create no Version, so the pointer checks above
            // cannot see them. Compare each replaced live row with its fork
            // baseline, holding the rows locked until the flip commits.
            $liveEditConflicts = new Rebaser($this->registry, new WorkspaceForkRevisions($this->schema), $this->schema)->analyse($workspace, lockLive: true);

            throw_if($liveEditConflicts->hasConflicts(), LiveEditConflictException::class, $workspace, $lockedLiveId, $liveEditConflicts->conflicts());

            $workspace->status = WorkspaceStatusEnum::Publishing;
            $workspace->save();

            if ($makeLive) {
                $this->assertNoUrlCollisions($workspace);
            }

            $manifest = [];
            $pendingRevisions = [];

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
                    $beforePayload = null;

                    if ($hasUuid && $workspaceRow->getAttribute('uuid') !== null) {
                        $liveRowQuery = $modelClass::query()
                            ->withoutGlobalScopes()
                            ->where('workspace_id', 0)
                            ->where('uuid', $workspaceRow->getAttribute('uuid'));

                        if ($this->tableHasColumn($table, 'deleted_at')) {
                            $liveRowQuery->whereNull('deleted_at');
                        }

                        $liveRow = $liveRowQuery->first();

                        $beforePayload = $liveRow instanceof Model
                            ? RecordPublishingRevisionAction::payloadFor($liveRow)
                            : null;

                        if ($makeLive) {
                            $liveDeleteQuery = $modelClass::query()
                                ->withoutGlobalScopes()
                                ->where('workspace_id', 0)
                                ->where('uuid', $workspaceRow->getAttribute('uuid'));

                            if ($this->tableHasColumn($table, 'deleted_at')) {
                                $liveDeleteQuery->whereNull('deleted_at');
                            }

                            $liveDeleteQuery->delete();
                        }
                    }

                    if (! $hasUuid && $registeredDraftable->naturalKey !== []) {
                        $beforePayload = $this->replaceNaturalKeyCounterpart($workspaceRow, $registeredDraftable->naturalKey, $makeLive);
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

                    $liveQuery = $modelClass::query()
                        ->withoutGlobalScopes()
                        ->where('workspace_id', 0);

                    if ($this->tableHasColumn($table, 'deleted_at')) {
                        $liveQuery->whereNull('deleted_at');
                    }

                    $liveIds = $liveQuery
                        ->pluck($modelInstance->getKeyName())
                        ->all();
                } else {
                    $liveIds = $workspaceRows
                        ->pluck($modelInstance->getKeyName())
                        ->all();
                }

                $manifest[$modelClass] = ManifestIds::encode($liveIds);
            }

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
        });

        // Dispatch afterPublish event
        $dispatcher->afterPublish($workspace);

        InvalidatePublishedWorkspaceFrontendCacheAction::run($publishedModelIds);

        event(new WorkspaceStateChanged($workspace, $previousStatus, $workspace->status, WorkspaceTransitionEnum::Published->value, $publishedBy, $notes));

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
                $this->publish($workspace, bypassWindow: $bypassWindow, bypassChecks: true);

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
     * @return array<int, array{site_id: int, language_id: int, url: string}>
     */
    public function detectUrlCollisions(Workspace $workspace): array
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
            ->distinct()
            ->get(['workspace_urls.site_id', 'workspace_urls.language_id', 'workspace_urls.url'])
            ->map(static fn (object $collision): array => [
                'site_id' => (int) $collision->site_id,
                'language_id' => (int) $collision->language_id,
                'url' => (string) $collision->url,
            ])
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

    private function assertNoUrlCollisions(Workspace $workspace): void
    {
        $collisions = $this->detectUrlCollisions($workspace);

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
     * publish revision's before payload. Returns that payload.
     *
     * @param  list<string>  $naturalKey
     * @return array<string, mixed>|null
     */
    private function replaceNaturalKeyCounterpart(Model $workspaceRow, array $naturalKey, bool $makeLive): ?array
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
            DB::table($workspaceRow->getTable())
                ->whereIn($workspaceRow->getKeyName(), (clone $query)->pluck($workspaceRow->getKeyName()))
                ->delete();
        }

        return $beforePayload;
    }

    private function tableHasColumn(string $table, string $column): bool
    {
        return $this->schema->hasColumn($table, $column);
    }

    private function tableExists(string $table): bool
    {
        return $this->schema->hasTable($table);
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
