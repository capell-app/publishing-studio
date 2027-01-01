<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Models\Concerns\HasUserstamps;
use Capell\Core\Models\Contracts\Userstampable;
use Capell\Core\Models\Page;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Activity\LogOptions;
use Capell\Core\Support\Activity\LogsActivity;
use Capell\PublishingStudio\Actions\CopyContentToDraftsAction;
use Capell\PublishingStudio\Actions\DiscardDraftContentAction;
use Capell\PublishingStudio\Actions\ReclaimWorkspaceShadowsAction;
use Capell\PublishingStudio\Actions\ReleaseWorkspaceShadowsAction;
use Capell\PublishingStudio\Data\WorkspaceSettingsData;
use Capell\PublishingStudio\Database\Factories\WorkspaceFactory;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceEventDispatcher;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\InvalidWorkspaceApprovalException;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Capell\PublishingStudio\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $color
 * @property WorkspaceStatusEnum $status
 * @property WorkspaceKindEnum $kind
 * @property int|null $base_version_id
 * @property int|null $cloned_from_id
 * @property WorkspaceSettingsData|null $settings
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $publish_at
 * @property CarbonImmutable|null $unpublish_at
 * @property CarbonImmutable|null $embargo_until
 * @property CarbonImmutable|null $review_reminder_at
 * @property CarbonImmutable|null $published_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $deleted_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Version|null $baseVersion
 * @property-read Version|null $publishedVersion
 * @property-read SchedulerEvent|null $latestPublishEvent
 * @property-read Collection<int, WorkspaceApproval> $approvals
 * @property-read Collection<int, PublishingRevision> $publishingRevisions
 */
class Workspace extends Model implements Userstampable
{
    use HasCapellTable;

    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory;

    use HasUserstamps;
    use HasUuids;
    use LogsActivity;
    use SoftDeletes;

    /** How long somebody who may delete a workspace can bring it back. */
    public const int DAYS_TO_RESTORE = 30;

    /** The scheduler runs every minute and hands its work to a queue, so a publish may start a little late. */
    private const int PUBLISH_GRACE_MINUTES = 5;

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'description',
        'color',
        'status',
        'kind',
        'base_version_id',
        'cloned_from_id',
        'settings',
        'submitted_at',
        'approved_at',
        'publish_at',
        'unpublish_at',
        'embargo_until',
        'review_reminder_at',
        'published_at',
    ];

    protected static string $factory = WorkspaceFactory::class;

    protected $attributes = [
        'status' => 'open',
        'kind' => 'manual',
    ];

    /** @return array<int, string> */
    #[Override]
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return BelongsTo<Version, $this>
     */
    public function baseVersion(): BelongsTo
    {
        return $this->belongsTo(Version::class, 'base_version_id');
    }

    /**
     * @return HasOne<Version, $this>
     */
    public function publishedVersion(): HasOne
    {
        return $this->hasOne(Version::class, 'source_workspace_id');
    }

    /** @return HasMany<PublishingRevision, $this> */
    public function publishingRevisions(): HasMany
    {
        return $this->hasMany(PublishingRevision::class);
    }

    /** @return HasMany<WorkspaceApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(WorkspaceApproval::class);
    }

    /** @return HasOne<WorkspaceApproval, $this> */
    public function latestApproval(): HasOne
    {
        return $this->hasOne(WorkspaceApproval::class)->latestOfMany();
    }

    /** @return HasOne<SchedulerEvent, $this> */
    public function latestPublishEvent(): HasOne
    {
        return $this->hasOne(SchedulerEvent::class)->ofMany(
            ['id' => 'max'],
            static fn (Builder $query): Builder => $query->where('event_type', SchedulerEventTypeEnum::Publish->value),
        );
    }

    /**
     * Whether the moment it was scheduled for has passed without it going
     * live. A publish that waits for the release window or the embargo is
     * still on its way, and so is one that is running or is only minutes late.
     */
    public function didNotGoLive(): bool
    {
        if ($this->status !== WorkspaceStatusEnum::Scheduled || $this->publish_at === null || $this->publish_at->isFuture()) {
            return false;
        }

        return match ($this->latestPublishEvent?->state) {
            SchedulerEventStateEnum::Failed, SchedulerEventStateEnum::SkippedStale => true,
            SchedulerEventStateEnum::Executing, SchedulerEventStateEnum::SkippedEmbargo, SchedulerEventStateEnum::SkippedReleaseWindow => false,
            default => $this->publish_at->lessThanOrEqualTo(CarbonImmutable::now()->subMinutes(self::PUBLISH_GRACE_MINUTES)),
        };
    }

    /** The status as people read it: one that missed its moment is not called scheduled. */
    public function statusLabel(): string
    {
        return $this->didNotGoLive()
            ? (string) __('capell-publishing-studio::scheduler.did_not_run.label')
            : (string) $this->status->getLabel();
    }

    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }

    /** A published or discarded workspace has nothing left to preview. */
    public function canStillBeRestored(): bool
    {
        return $this->deleted_at?->greaterThan(CarbonImmutable::now()->subDays(self::DAYS_TO_RESTORE)) === true;
    }

    public function isPreviewable(): bool
    {
        return ! $this->trashed() && ! $this->status->isTerminal();
    }

    public function isStale(): bool
    {
        $liveVersionId = Version::liveId();

        return $liveVersionId !== null
            && $this->base_version_id !== null
            && $this->base_version_id < $liveVersionId;
    }

    public function submitForApproval(AuthenticatedUser $user, ?string $notes = null): void
    {
        $previousStatus = $this->status;

        $this->status = WorkspaceStatusEnum::InReview;
        $this->submitted_at = CarbonImmutable::now();
        $this->save();

        $this->approvals()->create([
            'actionable_type' => $user->getMorphClass(),
            'actionable_id' => $user->getKey(),
            'level' => 1,
            'action' => WorkspaceApprovalActionEnum::Submitted->value,
            'notes' => $notes,
        ]);

        event(new WorkspaceStateChanged($this, $previousStatus, $this->status, WorkspaceTransitionEnum::Submitted->value, $user, $notes));
    }

    /**
     * Record one sign-off for the current review round. Only approvals given since
     * the latest submission count: sending a workspace back and resubmitting it
     * starts a fresh round, so earlier approvals (kept as history) never approve
     * content their reviewer did not see. Each level needs a different approver.
     *
     * The level is derived from the round; a caller-supplied level must match it.
     *
     * @throws InvalidWorkspaceApprovalException
     */
    public function approve(AuthenticatedUser $user, ?int $level = null, ?string $notes = null): void
    {
        $transitioned = DB::transaction(function () use ($user, $level, $notes): bool {
            $locked = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            throw_unless($locked->status === WorkspaceStatusEnum::InReview, InvalidWorkspaceApprovalException::notInReview($locked));
            throw_if($locked->hasApprovedCurrentRound($user) && ! $locked->hasEnoughSignOffs(), InvalidWorkspaceApprovalException::alreadyApprovedThisRound($locked));
            throw_if(WorkspaceApprovers::mustLeaveItToOthers($user, $locked), InvalidWorkspaceApprovalException::authorWhileOthersMayApprove($locked));

            $nextLevel = $locked->nextApprovalLevel();

            throw_if($level !== null && $level !== $nextLevel, InvalidWorkspaceApprovalException::levelOutOfTurn($locked, $level ?? $nextLevel, $nextLevel));

            $this->approvals()->create([
                'actionable_type' => $user->getMorphClass(),
                'actionable_id' => $user->getKey(),
                'level' => $nextLevel,
                'action' => WorkspaceApprovalActionEnum::Approved->value,
                'notes' => $notes,
            ]);

            if ($nextLevel < $locked->requiredApprovalLevels()) {
                return false;
            }

            $this->status = WorkspaceStatusEnum::Approved;
            $this->approved_at = CarbonImmutable::now();
            $this->save();

            return true;
        });

        if ($transitioned) {
            event(new WorkspaceStateChanged($this, WorkspaceStatusEnum::InReview, $this->status, WorkspaceTransitionEnum::Approved->value, $user, $notes));
        }
    }

    /** @return list<int> the sites its pages are on now */
    public function pageSiteIds(): array
    {
        return array_values(Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $this->getKey())
            ->whereNotNull('site_id')
            ->distinct()
            ->pluck('site_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
    }

    public function requiredApprovalLevels(): int
    {
        return max(1, $this->settings->requiredApprovalLevels ?? WorkspaceSettingsData::DEFAULT_APPROVAL_LEVELS);
    }

    /**
     * Whether the current review round has the sign-offs it needs. A workspace that waited for a second one under
     * the earlier default of two can have them while it is still in review.
     */
    public function hasEnoughSignOffs(): bool
    {
        return $this->currentRoundApprovals()->count() >= $this->requiredApprovalLevels();
    }

    /** The approval level the next sign-off in the current review round would give. */
    public function nextApprovalLevel(): int
    {
        return $this->currentRoundApprovals()->count() + 1;
    }

    /** Whether this user has already signed off the current review round. */
    public function hasApprovedCurrentRound(Authenticatable $user): bool
    {
        $table = (new WorkspaceApproval)->getTable();

        return $this->currentRoundApprovals()
            ->where($table . '.actionable_type', $user instanceof Model ? $user->getMorphClass() : $user::class)
            ->where($table . '.actionable_id', $user->getAuthIdentifier())
            ->exists();
    }

    /**
     * Approvals given since the latest submission. Rows from earlier rounds stay
     * in the history but no longer count towards the required levels.
     *
     * @return HasMany<WorkspaceApproval, $this>
     */
    public function currentRoundApprovals(): HasMany
    {
        $table = (new WorkspaceApproval)->getTable();

        return $this->approvals()
            ->where($table . '.action', WorkspaceApprovalActionEnum::Approved->value)
            ->where($table . '.id', '>', function (QueryBuilder $query) use ($table): void {
                $query->selectRaw('coalesce(max(submissions.id), 0)')
                    ->from($table, 'submissions')
                    ->where('submissions.workspace_id', $this->getKey())
                    ->where('submissions.action', WorkspaceApprovalActionEnum::Submitted->value);
            });
    }

    public function reject(AuthenticatedUser $user, int $level, string $notes): void
    {
        $previousStatus = $this->status;

        $this->approvals()->create([
            'actionable_type' => $user->getMorphClass(),
            'actionable_id' => $user->getKey(),
            'level' => $level,
            'action' => WorkspaceApprovalActionEnum::Rejected->value,
            'notes' => $notes,
        ]);

        $this->status = WorkspaceStatusEnum::Open;
        $this->submitted_at = null;
        $this->save();

        event(new WorkspaceStateChanged($this, $previousStatus, $this->status, WorkspaceTransitionEnum::Rejected->value, $user, $notes));
    }

    public function requestChanges(AuthenticatedUser $user, int $level, string $notes): void
    {
        $previousStatus = $this->status;

        $this->approvals()->create([
            'actionable_type' => $user->getMorphClass(),
            'actionable_id' => $user->getKey(),
            'level' => $level,
            'action' => WorkspaceApprovalActionEnum::ChangesRequested->value,
            'notes' => $notes,
        ]);

        $this->status = WorkspaceStatusEnum::Open;
        $this->submitted_at = null;
        $this->save();

        event(new WorkspaceStateChanged($this, $previousStatus, $this->status, WorkspaceTransitionEnum::ChangesRequested->value, $user, $notes));
    }

    public function markAbandoned(): void
    {
        $previousStatus = $this->status;

        $this->status = WorkspaceStatusEnum::Abandoned;
        $this->save();

        event(new WorkspaceStateChanged($this, $previousStatus, $this->status, WorkspaceTransitionEnum::Abandoned->value));
    }

    /**
     * Execute a callback with this workspace as the active context, then
     * restore whatever context was set before. Used by publish, rebase,
     * preview, and any admin operation that should see the workspace view.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runInContext(callable $callback): mixed
    {
        $previousWorkspace = WorkspaceContext::current();
        WorkspaceContext::set($this);

        try {
            return $callback();
        } finally {
            WorkspaceContext::set($previousWorkspace);
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return ActivityLogCompat::options('workspace', ['created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by']);
    }

    #[Override]
    protected static function boot(): void
    {
        parent::boot();

        static::deleting(function (Workspace $workspace): ?bool {
            /** @var WorkspaceEventDispatcher $dispatcher */
            $dispatcher = resolve(WorkspaceEventDispatcher::class);

            if (! $dispatcher->beforeDelete($workspace)) {
                return false;
            }

            return null; // Continue with deletion
        });

        static::deleted(function (Workspace $workspace): void {
            /** @var WorkspaceEventDispatcher $dispatcher */
            $dispatcher = resolve(WorkspaceEventDispatcher::class);

            $dispatcher->afterDelete($workspace);

            // A deleted workspace can never publish, so the live rows it was
            // shadowing are free for other drafts again.
            ReleaseWorkspaceShadowsAction::run($workspace);
            DiscardDraftContentAction::run($workspace);
        });

        // Its drafts were left without the content they had copied, so they start again with what is live now.
        static::restored(static function (Workspace $workspace): void {
            ReclaimWorkspaceShadowsAction::run($workspace);
            CopyContentToDraftsAction::run($workspace);
        });
    }

    #[Override]
    protected static function booted(): void
    {
        static::creating(function (self $workspace): void {
            if ($workspace->slug === null || $workspace->slug === '') {
                $workspace->slug = Str::slug($workspace->name) . '-' . Str::lower(Str::random(6));
            }

            if ($workspace->base_version_id === null) {
                $liveVersion = Version::currentLive();
                if ($liveVersion instanceof Version) {
                    $workspace->base_version_id = $liveVersion->id;
                }
            }
        });
    }

    /**
     * Workspaces whose current review round holds an approval from this user.
     *
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    protected function scopeApprovedInCurrentRoundBy(Builder $query, Authenticatable $user): Builder
    {
        $table = (new WorkspaceApproval)->getTable();
        $workspaces = $this->getTable();

        return $query->whereExists(function (QueryBuilder $approvals) use ($table, $workspaces, $user): void {
            $approvals->selectRaw('1')
                ->from($table, 'round_approvals')
                ->whereColumn('round_approvals.workspace_id', $workspaces . '.id')
                ->where('round_approvals.action', WorkspaceApprovalActionEnum::Approved->value)
                ->where('round_approvals.actionable_type', $user instanceof Model ? $user->getMorphClass() : $user::class)
                ->where('round_approvals.actionable_id', $user->getAuthIdentifier())
                ->where('round_approvals.id', '>', function (QueryBuilder $query) use ($table, $workspaces): void {
                    $query->selectRaw('coalesce(max(submissions.id), 0)')
                        ->from($table, 'submissions')
                        ->whereColumn('submissions.workspace_id', $workspaces . '.id')
                        ->where('submissions.action', WorkspaceApprovalActionEnum::Submitted->value);
                });
        });
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', WorkspaceStatusEnum::Open->value);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopeInReview(Builder $query): Builder
    {
        return $query->where('status', WorkspaceStatusEnum::InReview->value);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', WorkspaceStatusEnum::Approved->value);
    }

    /**
     * The same question as {@see self::didNotGoLive()}, for a list.
     *
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    protected function scopeWhichDidNotGoLive(Builder $query): Builder
    {
        return $query
            ->where('status', WorkspaceStatusEnum::Scheduled->value)
            ->where('publish_at', '<=', CarbonImmutable::now())
            ->where(static function (Builder $missed): void {
                $missed
                    ->whereHas('latestPublishEvent', static fn (Builder $event): Builder => $event->whereIn('state', [
                        SchedulerEventStateEnum::Failed->value,
                        SchedulerEventStateEnum::SkippedStale->value,
                    ]))
                    ->orWhere(static function (Builder $late): void {
                        $late
                            ->where('publish_at', '<=', CarbonImmutable::now()->subMinutes(self::PUBLISH_GRACE_MINUTES))
                            ->whereDoesntHave('latestPublishEvent', static fn (Builder $event): Builder => $event->whereIn('state', [
                                SchedulerEventStateEnum::Executing->value,
                                SchedulerEventStateEnum::SkippedEmbargo->value,
                                SchedulerEventStateEnum::SkippedReleaseWindow->value,
                            ]));
                    });
            });
    }

    /**
     * Scheduled, and still going to be published.
     *
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    protected function scopeStillScheduled(Builder $query): Builder
    {
        return $query
            ->where('status', WorkspaceStatusEnum::Scheduled->value)
            ->whereNotIn('id', self::query()->withTrashed()->select('id')->whichDidNotGoLive());
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopePublished(Builder $query): Builder
    {
        return $query->where('status', WorkspaceStatusEnum::Published->value);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [
            WorkspaceStatusEnum::Open->value,
            WorkspaceStatusEnum::InReview->value,
            WorkspaceStatusEnum::Approved->value,
        ]);
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => WorkspaceStatusEnum::class,
            'kind' => WorkspaceKindEnum::class,
            'settings' => WorkspaceSettingsData::class,
            'submitted_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'publish_at' => 'immutable_datetime',
            'unpublish_at' => 'immutable_datetime',
            'embargo_until' => 'immutable_datetime',
            'review_reminder_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }
}
