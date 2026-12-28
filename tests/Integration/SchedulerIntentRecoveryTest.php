<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CancelSchedulerEventAction;
use Capell\PublishingStudio\Actions\DashboardReports\BuildContentSchedulerEventsAction;
use Capell\PublishingStudio\Actions\ExecuteSchedulerEventAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SetWorkspaceSchedulerMetadataAction;
use Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\InvalidSchedulerMetadataException;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Models\SchedulerDelivery;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\WorkspaceReviewReminderNotification;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\Grammar as QueryGrammar;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function schedulerIntentLockGrammar(): QueryGrammar
{
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();

    return match (true) {
        $grammar instanceof MariaDbGrammar => new class($connection) extends MariaDbGrammar
        {
            protected function compileLock(QueryBuilder $query, $value): string
            {
                return '/* scheduler-row-lock */';
            }
        },
        $grammar instanceof MySqlGrammar => new class($connection) extends MySqlGrammar
        {
            protected function compileLock(QueryBuilder $query, $value): string
            {
                return '/* scheduler-row-lock */';
            }
        },
        $grammar instanceof SQLiteGrammar => new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(QueryBuilder $query, $value): string
            {
                return '/* scheduler-row-lock */';
            }
        },
        default => throw new RuntimeException(sprintf('Unsupported query grammar [%s].', $grammar::class)),
    };
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));
    config()->set('capell.publishing-studio.scheduler.max_attempts', 2);
    config()->set('capell.publishing-studio.scheduler.retry_backoff_minutes', [5]);
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    Role::findOrCreate('super_admin', 'web');
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->temporary();
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(WorkspaceDraftableFixture::class);

    $connection = DB::connection();
    $pdo = $connection->getPdo();

    // Server-backed package setup runs settings/schema DDL after RefreshDatabase
    // records its outer transaction level. MariaDB implicitly commits that DDL,
    // so restore the physical transaction expected by nested action savepoints.
    if ($connection->transactionLevel() === 1 && ! $pdo->inTransaction()) {
        $pdo->beginTransaction();
    }
});

afterEach(function (): void {
    $connection = DB::connection();
    $table = $connection->getQueryGrammar()->wrapTable('workspace_draftable_fixtures');
    $temporary = $connection->getDriverName() === 'mysql' ? ' temporary' : '';
    $connection->statement("drop{$temporary} table if exists {$table}");
    WorkspaceRegistry::reset();
    CarbonImmutable::setTestNow();
});

it('creates one fresh intent when an editor restores a cancelled schedule time', function (SchedulerEventTypeEnum $type, bool $cancel): void {
    Notification::fake();
    $actor = $this->createUserWithRole('super_admin');
    $this->actingAs($actor);
    // A reminder is only sent while a review round is open, to those who may still sign it off.
    $workspace = match ($type) {
        SchedulerEventTypeEnum::ReviewReminder => Workspace::factory()->inReview()->create(),
        SchedulerEventTypeEnum::Unpublish => Workspace::factory()->published()->create(['published_at' => now()->subDay()]),
        default => Workspace::factory()->approved()->create(),
    };
    $actor->givePermissionTo(Permission::findOrCreate(PublishingStudioPermission::ApproveWorkspace->value, 'web'));
    $page = Page::withoutEvents(fn (): Page => Page::factory()->create(['workspace_id' => $workspace->id, 'visible_until' => null]));
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Scheduled article',
    ]);
    if ($type === SchedulerEventTypeEnum::Unpublish) {
        $version = Version::query()->create([
            'uuid' => (string) Str::uuid(),
            'number' => 1,
            'name' => 'Published article',
            'is_live' => true,
            'manifest' => [Page::class => [$page->id]],
            'source_workspace_id' => $workspace->id,
            'published_at' => now()->subDay(),
        ]);
        RecordPublishingRevisionAction::run(Page::class, $page->id, $page->uuid, PublishingRevisionEventEnum::Published, null, [], $workspace, $version);
    }

    $scheduledFor = CarbonImmutable::now()->addHour();
    $schedule = function (CarbonImmutable $date) use ($type, $workspace, $actor): void {
        match ($type) {
            SchedulerEventTypeEnum::Publish => (new SchedulePublishAction)->schedule($workspace->refresh(), $date, $actor),
            SchedulerEventTypeEnum::Unpublish => SetWorkspaceSchedulerMetadataAction::run($workspace->refresh(), ['unpublish_at' => $date], $actor),
            SchedulerEventTypeEnum::ReviewReminder => SetWorkspaceSchedulerMetadataAction::run($workspace->refresh(), ['review_reminder_at' => $date], $actor),
            SchedulerEventTypeEnum::Embargo => throw new LogicException('Embargo is not an executable event.'),
        };
    };
    $schedule($scheduledFor);
    $original = SchedulerEvent::query()->sole();

    if ($cancel) {
        CancelSchedulerEventAction::run($original, $actor);
    } else {
        $schedule($scheduledFor->addHour());
    }

    $cancelledAttributes = $original->refresh()->getAttributes();
    expect($original->state)->toBe(SchedulerEventStateEnum::Cancelled);

    $schedule($scheduledFor);
    $schedule($scheduledFor);
    SyncWorkspaceSchedulerEventsAction::run($workspace->refresh());

    expect(SchedulerEvent::query()->where('state', SchedulerEventStateEnum::Scheduled->value)->count())->toBe(1);
    $current = SchedulerEvent::query()->where('state', SchedulerEventStateEnum::Scheduled->value)->sole();
    expect($current->id)->not->toBe($original->id)
        ->and($current->scheduled_for->equalTo($scheduledFor))->toBeTrue()
        ->and($current->actor_id)->toBe($actor->id)
        ->and($current->site_id)->toBe($page->site_id)
        ->and($original->refresh()->getAttributes())->toBe($cancelledAttributes)
        ->and(SchedulerEvent::query()->count())->toBe($cancel ? 2 : 3);

    CarbonImmutable::setTestNow($scheduledFor->addSecond());
    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and(RunDueSchedulerEventsAction::run())->toBe(0)
        ->and($current->refresh()->state)->toBe(SchedulerEventStateEnum::Executed);

    match ($type) {
        SchedulerEventTypeEnum::Publish => expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
            ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe(1),
        SchedulerEventTypeEnum::Unpublish => expect($page->refresh()->visible_until?->equalTo($scheduledFor))->toBeTrue(),
        SchedulerEventTypeEnum::ReviewReminder => Notification::assertSentToTimes($actor, WorkspaceReviewReminderNotification::class, 1),
        SchedulerEventTypeEnum::Embargo => throw new LogicException('Embargo is not an executable event.'),
    };
    if ($type === SchedulerEventTypeEnum::ReviewReminder) {
        expect(SchedulerDelivery::query()->count())->toBe(1);
    }
})->with([SchedulerEventTypeEnum::Publish, SchedulerEventTypeEnum::Unpublish, SchedulerEventTypeEnum::ReviewReminder])->with([true, false]);

it('projects a same-time replacement schedule while retaining cancelled history', function (): void {
    $workspace = Workspace::factory()->approved()->create([
        'name' => 'Restored campaign',
    ]);
    $scheduledFor = CarbonImmutable::now()->addDays(5);
    $scheduler = new SchedulePublishAction;

    $scheduler->schedule($workspace, $scheduledFor);

    $cancelled = SchedulerEvent::query()->sole();
    $scheduler->unschedule($workspace->refresh());
    $scheduler->schedule($workspace->refresh(), $scheduledFor);

    $replacement = SchedulerEvent::query()
        ->where('state', SchedulerEventStateEnum::Scheduled->value)
        ->sole();
    $projection = BuildContentSchedulerEventsAction::run(
        eventType: SchedulerEventTypeEnum::Publish,
        sourceType: 'workspace',
    );
    $history = BuildContentSchedulerEventsAction::run(
        eventType: SchedulerEventTypeEnum::Publish,
        sourceType: 'workspace',
        state: SchedulerEventStateEnum::Cancelled,
    );

    expect($projection)->toHaveCount(1)
        ->and($projection->sole()->id)->toBe('scheduler-event-' . $replacement->id)
        ->and($projection->sole()->state)->toBe(SchedulerEventStateEnum::Scheduled)
        ->and($history)->toHaveCount(1)
        ->and($history->sole()->id)->toBe('scheduler-event-' . $cancelled->id)
        ->and($history->sole()->state)->toBe(SchedulerEventStateEnum::Cancelled);

    test()->actingAsAdmin();
    $component = Livewire::test(ScheduledPublishingPage::class)
        ->filterTable('source_type', 'workspace');
    $page = $component->instance();
    throw_unless($page instanceof ScheduledPublishingPage, RuntimeException::class);

    $records = $page->getTableRecords();
    $rows = $records instanceof Collection ? $records : $records->items();
    $ids = [];
    foreach ($rows as $record) {
        $ids[] = capell_test_array($record)['id'];
    }
    expect($ids)->toBe(['scheduler-event-' . $replacement->id]);
});

it('does not overwrite an event claimed by a scheduler worker after reconciliation reads it', function (): void {
    $workspace = Workspace::factory()->approved()->create([
        'embargo_until' => CarbonImmutable::now()->addHour(),
    ]);
    SyncWorkspaceSchedulerEventsAction::run($workspace);
    $event = SchedulerEvent::query()->sole();
    $interleaved = false;

    SchedulerEvent::retrieved(function (SchedulerEvent $retrieved) use ($event, &$interleaved): void {
        if ($interleaved || ! $retrieved->is($event)) {
            return;
        }

        $interleaved = true;
        ExecuteSchedulerEventAction::run(SchedulerEvent::query()->findOrFail($retrieved->id));
    });

    SyncWorkspaceSchedulerEventsAction::run($workspace->refresh());

    expect($interleaved)->toBeTrue()
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($event->last_succeeded_at)->not->toBeNull();
});

it('locks an existing scheduler event before reconciling it', function (): void {
    $workspace = Workspace::factory()->approved()->create([
        'embargo_until' => CarbonImmutable::now()->addHour(),
    ]);
    SyncWorkspaceSchedulerEventsAction::run($workspace);

    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(schedulerIntentLockGrammar());
    $queries = [];
    $connection->listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        SyncWorkspaceSchedulerEventsAction::run($workspace->refresh());
    } finally {
        $connection->setQueryGrammar($originalGrammar);
    }

    expect(collect($queries)->contains(
        fn (string $query): bool => str_contains($query, 'publishing_scheduler_events')
            && str_contains($query, 'scheduler-row-lock'),
    ))->toBeTrue();
});

it('locks the current workspace before validating and mutating scheduler fields', function (string $operation): void {
    $workspace = $operation === 'unschedule'
        ? Workspace::factory()->scheduled(CarbonImmutable::now()->addHours(2))->create()
        : Workspace::factory()->approved()->create();
    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(schedulerIntentLockGrammar());
    $wrappedWorkspaces = $connection->getQueryGrammar()->wrapTable('workspaces');
    $queries = [];
    $connection->listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        match ($operation) {
            'metadata' => SetWorkspaceSchedulerMetadataAction::run($workspace, [
                'unpublish_at' => CarbonImmutable::now()->addHours(4),
            ]),
            'publish' => (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHours(2)),
            'unschedule' => (new SchedulePublishAction)->unschedule($workspace),
            default => throw new InvalidArgumentException("Unsupported scheduler mutation operation [{$operation}]."),
        };
    } finally {
        $connection->setQueryGrammar($originalGrammar);
    }

    $lockIndex = collect($queries)->search(
        fn (string $query): bool => str_contains($query, 'scheduler-row-lock'),
    );
    $updateIndex = collect($queries)->search(
        fn (string $query): bool => str_starts_with($query, "update {$wrappedWorkspaces}"),
    );

    throw_unless(is_int($lockIndex) && is_int($updateIndex), RuntimeException::class, 'Expected a locked workspace read and update.');

    expect($lockIndex)->toBeLessThan($updateIndex);
})->with(['metadata', 'publish', 'unschedule']);

it('rolls back standalone unscheduling when scheduler reconciliation fails', function (): void {
    $scheduledFor = CarbonImmutable::now()->addHours(2);
    $workspace = Workspace::factory()->approved()->create();
    $scheduler = new SchedulePublishAction;
    $scheduler->schedule($workspace, $scheduledFor);

    $event = SchedulerEvent::query()->sole();
    $failSchedulerUpdate = true;

    DB::listen(function (QueryExecuted $query) use (&$failSchedulerUpdate): void {
        if (! $failSchedulerUpdate
            || ! str_starts_with(mb_strtolower($query->sql), 'update')
            || ! str_contains($query->sql, 'publishing_scheduler_events')) {
            return;
        }

        $failSchedulerUpdate = false;

        throw new RuntimeException('Scheduler reconciliation failed.');
    });

    expect(fn (): Workspace => $scheduler->unschedule($workspace->refresh()))
        ->toThrow(RuntimeException::class, 'Scheduler reconciliation failed.');

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($workspace->publish_at?->equalTo($scheduledFor))->toBeTrue()
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::Scheduled);
});

it('dispatches cancellation transitions only after the outermost transaction commits', function (bool $nested): void {
    Notification::fake();
    $actor = $this->createUserWithRole('super_admin');
    $workspace = Workspace::factory()->approved()->create();
    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHours(2), $actor);
    $event = SchedulerEvent::query()->sole();
    $startingLevel = DB::transactionLevel();
    $transitions = [];

    Event::listen(WorkspaceStateChanged::class, function (WorkspaceStateChanged $transition) use ($event, &$transitions): void {
        $transitions[] = [
            'transition' => $transition,
            'transaction_level' => DB::transactionLevel(),
            'event_state' => $event->refresh()->state,
            'event_reason' => $event->skipped_reason,
            'workspace_status' => $transition->workspace->fresh()?->status,
            'publish_at' => $transition->workspace->fresh()?->publish_at,
        ];
    });

    if ($nested) {
        DB::transaction(function () use ($event, $actor, &$transitions): void {
            CancelSchedulerEventAction::run($event, $actor);

            expect($transitions)->toBe([]);
        });
    } else {
        CancelSchedulerEventAction::run($event, $actor);
    }

    expect($transitions)->toHaveCount(1);
    $observed = $transitions[0];
    expect($observed['transaction_level'])->toBe($startingLevel)
        ->and($observed['event_state'])->toBe(SchedulerEventStateEnum::Cancelled)
        ->and($observed['event_reason'])->toBe('cancelled_by_editor')
        ->and($observed['workspace_status'])->toBe(WorkspaceStatusEnum::Approved)
        ->and($observed['publish_at'])->toBeNull()
        ->and($observed['transition']->transition)->toBe(WorkspaceTransitionEnum::Unscheduled->value)
        ->and($observed['transition']->previousStatus)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($observed['transition']->newStatus)->toBe(WorkspaceStatusEnum::Approved)
        ->and($observed['transition']->actor)->toBe($actor);
})->with([false, true]);

it('discards cancellation transitions when the scheduler row save fails', function (): void {
    $scheduledFor = CarbonImmutable::now()->addHours(2);
    $workspace = Workspace::factory()->approved()->create();
    (new SchedulePublishAction)->schedule($workspace, $scheduledFor);
    $event = SchedulerEvent::query()->sole();
    $transitions = [];

    Event::listen(WorkspaceStateChanged::class, function (WorkspaceStateChanged $transition) use (&$transitions): void {
        $transitions[] = $transition;
    });
    SchedulerEvent::saving(function (SchedulerEvent $saving) use ($event): void {
        if ($saving->is($event) && $saving->skipped_reason === 'cancelled_by_editor') {
            throw new RuntimeException('Final cancellation save failed.');
        }
    });

    expect(function () use ($event): void {
        CancelSchedulerEventAction::run($event);
    })
        ->toThrow(RuntimeException::class, 'Final cancellation save failed.');

    DB::transaction(static function (): void {});

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($workspace->publish_at?->equalTo($scheduledFor))->toBeTrue()
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::Scheduled)
        ->and($event->skipped_reason)->toBeNull()
        ->and($transitions)->toBe([]);
});

it('discards cancellation transitions when an enclosing transaction rolls back', function (): void {
    $scheduledFor = CarbonImmutable::now()->addHours(2);
    $workspace = Workspace::factory()->approved()->create();
    (new SchedulePublishAction)->schedule($workspace, $scheduledFor);
    $event = SchedulerEvent::query()->sole();
    $transitions = [];

    Event::listen(WorkspaceStateChanged::class, function (WorkspaceStateChanged $transition) use (&$transitions): void {
        $transitions[] = $transition;
    });

    expect(function () use ($event): void {
        DB::transaction(function () use ($event): void {
            CancelSchedulerEventAction::run($event);

            throw new RuntimeException('Enclosing operation failed.');
        });
    })->toThrow(RuntimeException::class, 'Enclosing operation failed.');

    DB::transaction(static function (): void {});

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($workspace->publish_at?->equalTo($scheduledFor))->toBeTrue()
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::Scheduled)
        ->and($event->skipped_reason)->toBeNull()
        ->and($transitions)->toBe([]);
});

it('reconciles from locked workspace intent when a stale editor updates another scheduler field', function (): void {
    $firstPublishAt = CarbonImmutable::now()->addHours(2);
    $finalPublishAt = CarbonImmutable::now()->addHours(3);
    $reminderAt = CarbonImmutable::now()->addHour();
    $workspace = Workspace::factory()->approved()->create();
    $scheduler = new SchedulePublishAction;

    $scheduler->schedule($workspace, $firstPublishAt);

    $staleWorkspace = Workspace::query()->whereKey($workspace->id)->firstOrFail();
    $scheduler->schedule($workspace->refresh(), $finalPublishAt);

    SetWorkspaceSchedulerMetadataAction::run($staleWorkspace, [
        'review_reminder_at' => $reminderAt,
    ]);

    $activePublishEvents = SchedulerEvent::query()
        ->where('event_type', SchedulerEventTypeEnum::Publish->value)
        ->where('state', SchedulerEventStateEnum::Scheduled->value)
        ->get();
    $persistedWorkspace = $workspace->refresh();

    expect($activePublishEvents)->toHaveCount(1);
    expect($activePublishEvents->sole()->scheduled_for->equalTo($finalPublishAt))->toBeTrue()
        ->and($persistedWorkspace->publish_at?->equalTo($finalPublishAt))->toBeTrue()
        ->and($persistedWorkspace->review_reminder_at?->equalTo($reminderAt))->toBeTrue();
});

it('rejects stale metadata that conflicts with the locked current publish intent', function (): void {
    $firstPublishAt = CarbonImmutable::now()->addHours(4);
    $finalPublishAt = CarbonImmutable::now()->addHours(2);
    $invalidReminderAt = CarbonImmutable::now()->addHours(3);
    $workspace = Workspace::factory()->approved()->create();
    $scheduler = new SchedulePublishAction;

    $scheduler->schedule($workspace, $firstPublishAt);

    $staleWorkspace = Workspace::query()->whereKey($workspace->id)->firstOrFail();
    $scheduler->schedule($workspace->refresh(), $finalPublishAt);

    expect(fn (): Workspace => SetWorkspaceSchedulerMetadataAction::run($staleWorkspace, [
        'review_reminder_at' => $invalidReminderAt,
    ]))->toThrow(InvalidSchedulerMetadataException::class);

    $persistedWorkspace = $workspace->refresh();

    expect($persistedWorkspace->publish_at?->equalTo($finalPublishAt))->toBeTrue()
        ->and($persistedWorkspace->review_reminder_at)->toBeNull()
        ->and(SchedulerEvent::query()
            ->where('event_type', SchedulerEventTypeEnum::Publish->value)
            ->where('state', SchedulerEventStateEnum::Scheduled->value)
            ->sole()
            ->scheduled_for
            ->equalTo($finalPublishAt))->toBeTrue();
});

it('rejects a stale publish time that conflicts with locked current metadata', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $staleWorkspace = Workspace::query()->whereKey($workspace->id)->firstOrFail();
    $unpublishAt = CarbonImmutable::now()->addHours(2);
    $invalidPublishAt = CarbonImmutable::now()->addHours(3);

    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $unpublishAt]);

    expect(fn (): Workspace => (new SchedulePublishAction)->schedule($staleWorkspace, $invalidPublishAt))
        ->toThrow(InvalidSchedulerMetadataException::class);

    $persistedWorkspace = $workspace->refresh();

    expect($persistedWorkspace->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($persistedWorkspace->publish_at)->toBeNull()
        ->and($persistedWorkspace->unpublish_at?->equalTo($unpublishAt))->toBeTrue()
        ->and(SchedulerEvent::query()->where('event_type', SchedulerEventTypeEnum::Publish->value)->count())->toBe(0);
});

it('cancels a deferred publish when the workspace is unscheduled', function (SchedulerEventStateEnum $deferredState): void {
    $scheduledFor = CarbonImmutable::now()->addHour();
    $workspace = Workspace::factory()->scheduled($scheduledFor)->create();
    SyncWorkspaceSchedulerEventsAction::run($workspace);
    $event = SchedulerEvent::query()->sole();
    $event->forceFill([
        'state' => $deferredState,
        'skipped_reason' => $deferredState->value,
    ])->save();

    (new SchedulePublishAction)->unschedule($workspace);

    expect($event->refresh()->state)->toBe(SchedulerEventStateEnum::Cancelled)
        ->and($event->skipped_reason)->toBe('superseded')
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($workspace->publish_at)->toBeNull();

    CarbonImmutable::setTestNow($scheduledFor->addSecond());

    expect(RunDueSchedulerEventsAction::run())->toBe(0);
})->with([
    SchedulerEventStateEnum::SkippedEmbargo,
    SchedulerEventStateEnum::SkippedReleaseWindow,
]);

it('preserves retry deadlines and exhausted failures for real due workspaces', function (bool $exhausted): void {
    $actor = $this->createUserWithRole('super_admin');
    $workspace = Workspace::factory()->approved()->create();
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Retry article',
    ]);
    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addMinute(), $actor);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
    $event = SchedulerEvent::query()->sole();
    $event->markFailed(new RuntimeException('Publisher unavailable.'));
    if ($exhausted) {
        $event->markFailed(new RuntimeException('Publisher still unavailable.'));
    }

    $failureAttributes = $event->getAttributes();

    foreach (range(1, 3) as $tick) {
        expect(RunDueSchedulerEventsAction::run())->toBe(0)
            ->and($event->refresh()->getAttributes())->toBe($failureAttributes)
            ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
            ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe(0);
    }

    SyncWorkspaceSchedulerEventsAction::run($workspace);
    expect($event->refresh()->getAttributes())->toBe($failureAttributes);

    CarbonImmutable::setTestNow($event->next_attempt_at ?? CarbonImmutable::now()->addMinutes(6));
    expect(RunDueSchedulerEventsAction::run())->toBe($exhausted ? 0 : 1)
        ->and(RunDueSchedulerEventsAction::run())->toBe(0)
        ->and($event->refresh()->state)->toBe($exhausted ? SchedulerEventStateEnum::Failed : SchedulerEventStateEnum::Executed)
        ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe($exhausted ? 0 : 1);
})->with([false, true]);

it('preserves exhausted stale execution diagnostics across repeated ticks', function (): void {
    $workspace = Workspace::factory()->scheduled('2026-05-01 08:00:00')->create();
    SyncWorkspaceSchedulerEventsAction::run($workspace);
    $event = SchedulerEvent::query()->sole();
    $event->forceFill([
        'state' => SchedulerEventStateEnum::Executing,
        'claimed_at' => now()->subMinutes(61),
        'failure_count' => 1,
    ])->save();

    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::Failed)
        ->and($event->failure_count)->toBe(2)
        ->and($event->last_failure_class)->toBe('stale_execution');
    $failureAttributes = $event->getAttributes();
    foreach (range(1, 3) as $tick) {
        expect(RunDueSchedulerEventsAction::run())->toBe(0)
            ->and($event->refresh()->getAttributes())->toBe($failureAttributes)
            ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe(0);
    }
});

it('preserves a failed intent whose execution time was deferred by a release window', function (): void {
    $workspace = Workspace::factory()->scheduled('2026-05-01 08:00:00')->create();
    SyncWorkspaceSchedulerEventsAction::run($workspace);
    $event = SchedulerEvent::query()->sole();
    $event->markSkippedUntilReleaseWindowOpens('release_window_closed', CarbonImmutable::now()->subMinute());
    $event->markFailed(new RuntimeException('Publisher unavailable after the window opened.'));

    $failureAttributes = $event->getAttributes();

    foreach (range(1, 3) as $tick) {
        expect(RunDueSchedulerEventsAction::run())->toBe(0)
            ->and($event->refresh()->getAttributes())->toBe($failureAttributes);
    }
});

it('does not recreate an executed event when the same metadata is saved again', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $date = CarbonImmutable::now()->addHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $date]);
    $event = SchedulerEvent::query()->sole();
    $event->markExecuted();

    $executedAttributes = $event->getAttributes();

    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $date]);
    SyncWorkspaceSchedulerEventsAction::run($workspace);
    expect(SchedulerEvent::query()->count())->toBe(1)
        ->and($event->refresh()->getAttributes())->toBe($executedAttributes);
});

it('ignores a stale cancellation after the event has executed', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $date = CarbonImmutable::now()->addHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $date]);
    $staleEvent = SchedulerEvent::query()->sole();
    $completedEvent = SchedulerEvent::query()->sole();
    $completedEvent->markExecuted();

    $executedAttributes = $completedEvent->getAttributes();

    CancelSchedulerEventAction::run($staleEvent);
    SetWorkspaceSchedulerMetadataAction::run($workspace->refresh(), ['unpublish_at' => $date]);

    expect(SchedulerEvent::query()->count())->toBe(1)
        ->and($completedEvent->refresh()->getAttributes())->toBe($executedAttributes);
});

it('executes current workspace intent from cancelled legacy history during a routine tick', function (): void {
    $workspace = Workspace::factory()->published()->create(['published_at' => now()->subDay()]);
    $page = Page::withoutEvents(fn (): Page => Page::factory()->create());
    $version = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 1,
        'name' => 'Campaign',
        'is_live' => true,
        'manifest' => [Page::class => [$page->id]],
        'source_workspace_id' => $workspace->id,
        'published_at' => now()->subDay(),
    ]);
    RecordPublishingRevisionAction::run(Page::class, $page->id, $page->uuid, PublishingRevisionEventEnum::Published, null, [], $workspace, $version);
    $date = CarbonImmutable::now()->addHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $date]);
    $cancelled = SchedulerEvent::query()->sole();
    $cancelled->forceFill([
        'state' => SchedulerEventStateEnum::Cancelled,
        'skipped_reason' => 'cancelled_by_editor',
    ])->save();
    $cancelledAttributes = $cancelled->getAttributes();

    CarbonImmutable::setTestNow($date->addSecond());
    $processed = RunDueSchedulerEventsAction::run();
    $processedAgain = RunDueSchedulerEventsAction::run();

    expect(SchedulerEvent::query()->where('event_type', SchedulerEventTypeEnum::Unpublish->value)->count())->toBe(2)
        ->and($processed)->toBe(1)
        ->and($processedAgain)->toBe(0)
        ->and($cancelled->refresh()->getAttributes())->toBe($cancelledAttributes)
        ->and($workspace->refresh()->unpublish_at?->equalTo($date))->toBeTrue();

    $replacement = SchedulerEvent::query()->whereKeyNot($cancelled->id)->sole();

    expect($replacement->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($replacement->scheduled_for->equalTo($date))->toBeTrue();
});

it('preserves publish authority when routine repair replaces cancelled legacy history', function (): void {
    $site = Site::factory()->create();
    Role::findOrCreate('site-publisher', 'web');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value, 'web');
    $actor = $this->createUserWithRole('site-publisher');
    DB::table('model_has_roles')->where('model_id', $actor->id)->where('model_type', $actor->getMorphClass())
        ->update(['team_id' => $site->id]);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    $actor->unsetRelation('roles');
    $actor->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);

    $workspace = Workspace::factory()->approved()->create();
    Page::withoutEvents(fn (): Page => Page::factory()->create(['workspace_id' => $workspace->id, 'site_id' => $site->id]));
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Legacy scheduled article',
    ]);
    $scheduledFor = CarbonImmutable::now()->addHour();
    (new SchedulePublishAction)->schedule($workspace, $scheduledFor, $actor);
    $cancelled = SchedulerEvent::query()->sole();
    $cancelled->forceFill([
        'state' => SchedulerEventStateEnum::Cancelled,
        'skipped_reason' => 'cancelled_by_editor',
    ])->save();

    DB::table('model_has_roles')->where('model_id', $actor->id)->where('model_type', $actor->getMorphClass())
        ->update(['team_id' => Site::factory()->create()->id]);
    CarbonImmutable::setTestNow($scheduledFor->addSecond());

    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and(RunDueSchedulerEventsAction::run())->toBe(0);

    $replacement = SchedulerEvent::query()->whereKeyNot($cancelled->id)->sole();

    expect($replacement->actor_type)->toBe($actor->getMorphClass())
        ->and($replacement->actor_id)->toBe($actor->id)
        ->and($replacement->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($replacement->skipped_reason)->toBe('actor_publish_permission_revoked')
        ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe(0);
});

it('creates a new publish intent when an editor reschedules skipped stale history back to the same time', function (): void {
    $actor = $this->createUserWithRole('super_admin');
    $workspace = Workspace::factory()->approved()->create();
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Rescheduled article',
    ]);
    $firstScheduledFor = CarbonImmutable::now()->addHour();
    $secondScheduledFor = CarbonImmutable::now()->addHours(2);
    $scheduler = new SchedulePublishAction;
    $scheduler->schedule($workspace, $firstScheduledFor, $actor);

    $skipped = SchedulerEvent::query()->sole();
    $skipped->markSkipped(SchedulerEventStateEnum::SkippedStale, 'actor_publish_permission_revoked');

    $skippedAttributes = $skipped->getAttributes();

    $scheduler->schedule($workspace->refresh(), $secondScheduledFor, $actor);
    $scheduler->schedule($workspace->refresh(), $firstScheduledFor, $actor);

    expect($skipped->refresh()->getAttributes())->toBe($skippedAttributes)
        ->and(SchedulerEvent::query()->count())->toBe(3);

    $replacement = SchedulerEvent::query()
        ->where('state', SchedulerEventStateEnum::Scheduled->value)
        ->sole();

    expect($replacement->scheduled_for->equalTo($firstScheduledFor))->toBeTrue()
        ->and($replacement->actor_id)->toBe($actor->id);

    CarbonImmutable::setTestNow($firstScheduledFor->addSecond());

    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and($replacement->refresh()->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe(1);
});

it('reauthorises a replacement publish against its initiating editors current site access', function (bool $revokeSite): void {
    $site = Site::factory()->create();
    Role::findOrCreate('site-publisher', 'web');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value, 'web');
    $actor = $this->createUserWithRole('site-publisher');
    DB::table('model_has_roles')->where('model_id', $actor->id)->where('model_type', $actor->getMorphClass())
        ->update(['team_id' => $site->id]);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    $actor->unsetRelation('roles');
    $actor->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);

    $workspace = Workspace::factory()->approved()->create();
    Page::withoutEvents(fn (): Page => Page::factory()->create(['workspace_id' => $workspace->id, 'site_id' => $site->id]));
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Authorised article',
    ]);
    expect(Gate::forUser($actor)->allows('publish', $workspace))->toBeTrue();
    $scheduledFor = CarbonImmutable::now()->addHour();
    $schedule = new SchedulePublishAction;
    $schedule->schedule($workspace, $scheduledFor, $actor);
    $schedule->unschedule($workspace, $actor);
    $schedule->schedule($workspace, $scheduledFor, $actor);

    if ($revokeSite) {
        DB::table('model_has_roles')->where('model_id', $actor->id)->where('model_type', $actor->getMorphClass())
            ->update(['team_id' => Site::factory()->create()->id]);
    }

    CarbonImmutable::setTestNow($scheduledFor->addSecond());
    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and(RunDueSchedulerEventsAction::run())->toBe(0);
    $current = SchedulerEvent::query()->latest('id')->firstOrFail();
    expect($current->state)->toBe($revokeSite ? SchedulerEventStateEnum::SkippedStale : SchedulerEventStateEnum::Executed)
        ->and($current->skipped_reason)->toBe($revokeSite ? 'actor_publish_permission_revoked' : null)
        ->and(Version::query()->where('source_workspace_id', $workspace->id)->count())->toBe($revokeSite ? 0 : 1);
})->with([false, true]);

it('keeps a pending publish current without transferring its authority to an unrelated metadata editor', function (): void {
    $publisher = $this->createUserWithRole('super_admin');
    $editor = $this->createUser();
    $workspace = Workspace::factory()->approved()->create();
    WorkspaceDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Pending article',
    ]);
    $scheduledFor = CarbonImmutable::now()->addHour();
    (new SchedulePublishAction)->schedule($workspace, $scheduledFor, $publisher);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

    SetWorkspaceSchedulerMetadataAction::run($workspace, ['embargo_until' => $scheduledFor->subMinute()], $editor);

    $publishEvent = SchedulerEvent::query()->where('event_type', SchedulerEventTypeEnum::Publish->value)->sole();
    expect($publishEvent->actor_id)->toBe($publisher->id)
        ->and($publishEvent->schedule_version)->toBe($workspace->updated_at?->getTimestamp());
    CarbonImmutable::setTestNow($scheduledFor->addSecond());
    expect(RunDueSchedulerEventsAction::run())->toBe(1)
        ->and($publishEvent->refresh()->state)->toBe(SchedulerEventStateEnum::Executed);
});
