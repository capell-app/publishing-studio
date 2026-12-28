<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\BuildSchedulerIcalFeedAction;
use Capell\PublishingStudio\Actions\BuildSchedulerRecoveryStatusAction;
use Capell\PublishingStudio\Actions\DashboardReports\BuildContentSchedulerEventsAction;
use Capell\PublishingStudio\Actions\ExecuteSchedulerEventAction;
use Capell\PublishingStudio\Actions\ExpireWorkspacePublicVisibilityAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\ResolveSchedulerIcalFeedAction;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SendWorkspaceReviewReminderAction;
use Capell\PublishingStudio\Actions\SetWorkspaceSchedulerMetadataAction;
use Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction;
use Capell\PublishingStudio\Data\SchedulerEventData;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\SchedulerIcalFeedScopeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidSchedulerMetadataException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\SchedulerIcalToken;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\WorkspaceReviewReminderNotification;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\LaravelDefaultCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** The revision that publishing a workspace records for each of its pages. */
function recordThatItPublished(Workspace $workspace, Version $version, Page $page): void
{
    RecordPublishingRevisionAction::run(Page::class, $page->id, $page->uuid, PublishingRevisionEventEnum::Published, null, [], $workspace, $version);
}

it('surfaces stuck and exhausted scheduler events for recovery', function (): void {
    config()->set('capell.publishing-studio.scheduler.max_attempts', 3);
    config()->set('capell.publishing-studio.scheduler.stale_after_minutes', 60);
    $workspace = Workspace::factory()->approved()->create();
    $baseAttributes = [
        'event_type' => SchedulerEventTypeEnum::Publish,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->getKey(),
        'workspace_id' => $workspace->getKey(),
        'scheduled_for' => now()->subHour(),
        'idempotency_key' => 'recovery-status',
    ];
    SchedulerEvent::query()->create([
        ...$baseAttributes,
        'state' => SchedulerEventStateEnum::Executing,
        'claimed_at' => now()->subMinutes(61),
    ]);
    SchedulerEvent::query()->create(array_replace($baseAttributes, [
        'idempotency_key' => 'recovery-status-exhausted',
        'state' => SchedulerEventStateEnum::Failed,
        'failure_count' => 3,
    ]));

    $status = BuildSchedulerRecoveryStatusAction::run();

    expect($status->stuckCount)->toBe(1)
        ->and($status->exhaustedCount)->toBe(1)
        ->and($status->oldestAgeMinutes)->toBeGreaterThanOrEqual(60);
});

it('persists scheduler events when metadata is saved', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->approved()->create();

    SetWorkspaceSchedulerMetadataAction::run($workspace, [
        'unpublish_at' => CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC'),
        'review_reminder_at' => CarbonImmutable::parse('2026-05-02 09:00:00', 'UTC'),
    ]);

    $eventTypes = SchedulerEvent::query()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->map(fn (SchedulerEvent $event): string => $event->event_type->value)
        ->all();

    expect($eventTypes)
        ->toContain(SchedulerEventTypeEnum::Unpublish->value)
        ->toContain(SchedulerEventTypeEnum::ReviewReminder->value);
});

it('rejects unpublish before publish', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->scheduled('2026-05-10 09:00:00')->create();

    SetWorkspaceSchedulerMetadataAction::run($workspace, [
        'unpublish_at' => CarbonImmutable::parse('2026-05-09 09:00:00', 'UTC'),
    ]);
})->throws(InvalidSchedulerMetadataException::class);

it('expires public visibility without deleting the published page', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->published()->create();
    // The fixture page is not the subject of this test. Avoid running the
    // frontend cache observer while constructing it; the action exercises its
    // own invalidation path after the bulk visibility update.
    $page = Page::withoutEvents(fn (): Page => Page::factory()->create([
        'name' => 'Campaign page',
        'visible_from' => CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'),
        'visible_until' => null,
    ]));

    $version = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 10,
        'name' => 'Campaign',
        'is_live' => true,
        'manifest' => [Page::class => [$page->id]],
        'source_workspace_id' => $workspace->id,
        'published_at' => CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'),
    ]);
    recordThatItPublished($workspace, $version, $page);

    ExpireWorkspacePublicVisibilityAction::run($workspace, CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $freshPage = $page->fresh();

    if ($freshPage === null) {
        throw new RuntimeException('The scheduled page was not persisted.');
    }

    expect($freshPage->visible_until?->toDateTimeString())->toBe('2026-05-12 09:00:00');
});

it('executes unpublish scheduler events idempotently', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->published()->create();
    $page = Page::withoutEvents(fn (): Page => Page::factory()->create(['visible_until' => null]));

    $version = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 11,
        'name' => 'Campaign',
        'is_live' => true,
        'manifest' => [Page::class => [$page->id]],
        'source_workspace_id' => $workspace->id,
        'published_at' => CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'),
    ]);
    recordThatItPublished($workspace, $version, $page);

    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Unpublish,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-12 08:59:00', 'UTC'),
        'schedule_version' => $workspace->updated_at?->getTimestamp() ?? now()->getTimestamp(),
        'idempotency_key' => 'test-unpublish-' . $workspace->id,
    ]);

    ExecuteSchedulerEventAction::run($event);
    ExecuteSchedulerEventAction::run($event->fresh());

    $freshPage = $page->fresh();

    if ($freshPage === null) {
        throw new RuntimeException('The unpublished page was not persisted.');
    }

    expect($event->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($event->failure_count)->toBe(0)
        ->and($freshPage->visible_until)->not->toBeNull();
});

it('skips stale and missing scheduler sources without publishing old workspace state', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->published()->create([
        'updated_at' => CarbonImmutable::parse('2026-05-12 08:30:00', 'UTC'),
    ]);
    $alreadyExecuted = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Embargo,
        'state' => SchedulerEventStateEnum::Executed,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC'),
        'idempotency_key' => 'already-executed',
    ]);
    $stalePublish = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Publish,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC'),
        'schedule_version' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC')->getTimestamp(),
        'idempotency_key' => 'stale-publish',
    ]);
    $missingWorkspaceUnpublish = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Unpublish,
        'state' => SchedulerEventStateEnum::Failed,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => 999999,
        'workspace_id' => null,
        'scheduled_for' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC'),
        'schedule_version' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC')->getTimestamp(),
        'idempotency_key' => 'missing-workspace-unpublish',
    ]);
    $embargo = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Embargo,
        'state' => SchedulerEventStateEnum::SkippedReleaseWindow,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC'),
        'idempotency_key' => 'embargo-retry',
    ]);

    ExecuteSchedulerEventAction::run($alreadyExecuted);
    ExecuteSchedulerEventAction::run($stalePublish);
    ExecuteSchedulerEventAction::run($missingWorkspaceUnpublish);
    ExecuteSchedulerEventAction::run($embargo);

    expect($alreadyExecuted->refresh()->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($stalePublish->refresh()->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($stalePublish->skipped_reason)->toBe('schedule_superseded')
        ->and($missingWorkspaceUnpublish->refresh()->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($missingWorkspaceUnpublish->skipped_reason)->toBe('workspace_missing')
        ->and($embargo->refresh()->state)->toBe(SchedulerEventStateEnum::Executed);
});

it('skips a scheduled publish when its initiating actor has lost publish authority', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $actor = User::factory()->create();
    $workspace = Workspace::factory()->scheduled('2026-05-12 08:00:00')->create();
    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Publish,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'actor_type' => $actor->getMorphClass(),
        'actor_id' => $actor->getKey(),
        'scheduled_for' => now()->subMinute(),
        'schedule_version' => $workspace->updated_at?->getTimestamp() ?? now()->getTimestamp(),
        'idempotency_key' => 'revoked-publish-authority',
    ]);

    ExecuteSchedulerEventAction::run($event);

    expect($event->refresh()->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($event->skipped_reason)->toBe('actor_publish_permission_revoked')
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
});

it('does not duplicate synced workspace events with legacy scheduler columns', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->scheduled('2026-05-04 09:00:00')->create([
        'name' => 'Synced campaign',
    ]);

    SyncWorkspaceSchedulerEventsAction::run($workspace);

    $events = BuildContentSchedulerEventsAction::run(
        eventType: SchedulerEventTypeEnum::Publish,
        sourceType: 'workspace',
    );

    expect($events->filter(fn (SchedulerEventData $event): bool => $event->title === 'Synced campaign'))->toHaveCount(1);
});

it('does not resurrect executed due events from legacy due columns', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->published()->create([
        'unpublish_at' => CarbonImmutable::parse('2026-05-12 08:00:00', 'UTC'),
    ]);
    $page = Page::withoutEvents(fn (): Page => Page::factory()->create(['visible_until' => null]));

    $version = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 12,
        'name' => 'Campaign',
        'is_live' => true,
        'manifest' => [Page::class => [$page->id]],
        'source_workspace_id' => $workspace->id,
        'published_at' => CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'),
    ]);
    recordThatItPublished($workspace, $version, $page);

    SyncWorkspaceSchedulerEventsAction::run($workspace);
    RunDueSchedulerEventsAction::run(includePublish: false);
    RunDueSchedulerEventsAction::run(includePublish: false);

    $event = SchedulerEvent::query()
        ->where('workspace_id', $workspace->id)
        ->where('event_type', SchedulerEventTypeEnum::Unpublish->value)
        ->firstOrFail();

    expect($event->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($event->last_succeeded_at)->not->toBeNull()
        ->and($event->failure_count)->toBe(0);
});

it('backs off failed scheduler events and stops after the attempt cap', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));
    config()->set('capell.publishing-studio.scheduler.max_attempts', 2);
    config()->set('capell.publishing-studio.scheduler.retry_backoff_minutes', [5]);
    $workspace = Workspace::factory()->create();
    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Unpublish,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => 999_999,
        'workspace_id' => null,
        'scheduled_for' => now()->subMinute(),
        'idempotency_key' => 'backoff-test',
    ]);

    $event->markFailed(new RuntimeException('Transient failure.'));

    expect($event->failure_count)->toBe(1)
        ->and($event->next_attempt_at?->toDateTimeString())->toBe('2026-05-12 09:05:00')
        ->and(RunDueSchedulerEventsAction::run(includePublish: false))->toBe(0);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:05:01', 'UTC'));

    expect(RunDueSchedulerEventsAction::run(includePublish: false))->toBe(1)
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::SkippedStale);

    $capped = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Unpublish,
        'state' => SchedulerEventStateEnum::Failed,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => 999_998,
        'workspace_id' => null,
        'scheduled_for' => now()->subMinute(),
        'idempotency_key' => 'attempt-cap-test',
        'failure_count' => 2,
    ]);

    RunDueSchedulerEventsAction::run(includePublish: false);

    expect($capped->refresh()->state)->toBe(SchedulerEventStateEnum::Failed)
        ->and($capped->last_attempted_at)->toBeNull();
});

it('only reclaims executing scheduler events after the long-running safety window', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-12 09:00:00', 'UTC'));
    config()->set('capell.publishing-studio.scheduler.stale_after_minutes', 60);
    $workspace = Workspace::factory()->create();
    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Unpublish,
        'state' => SchedulerEventStateEnum::Executing,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => 999_999,
        'workspace_id' => null,
        'scheduled_for' => now()->subHour(),
        'idempotency_key' => 'stale-execution-test',
        'claimed_at' => now()->subMinutes(30),
    ]);

    expect(RunDueSchedulerEventsAction::run(includePublish: false))->toBe(0);

    $event->forceFill(['claimed_at' => now()->subMinutes(61)])->save();

    expect(RunDueSchedulerEventsAction::run(includePublish: false))->toBe(1)
        ->and($event->refresh()->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($event->failure_count)->toBe(1)
        ->and($event->last_failure_class)->toBe('stale_execution');
});

it('excludes unsafe legacy workspace events from scoped iCal feeds', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    Workspace::factory()->scheduled('2026-05-04 09:00:00')->create([
        'name' => 'Legacy global campaign',
    ]);

    SchedulerIcalToken::query()->create([
        'token_hash' => hash('sha256', 'scoped-token'),
        'scope' => SchedulerIcalFeedScopeEnum::Mine,
        'owner_type' => 'editor',
        'owner_id' => 123,
    ]);

    $feed = BuildSchedulerIcalFeedAction::run(SchedulerIcalToken::query()->firstOrFail());

    expect($feed)->not->toContain('Legacy global campaign');
});

it('protects the public iCal route with tokens, revocation, and conditional responses', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->create(['name' => 'Feed campaign']);
    Permission::findOrCreate('ViewAny:Workspace', 'web');
    $owner = test()->createUserWithPermission('ViewAny:Workspace');
    SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::Publish,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-03 09:00:00', 'UTC'),
        'idempotency_key' => 'feed-event',
    ]);
    $token = SchedulerIcalToken::query()->create([
        'token_hash' => hash('sha256', 'validfeedtoken'),
        'scope' => SchedulerIcalFeedScopeEnum::Mine,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->id,
    ]);

    $this->get('/capell/publishing-studio/scheduler/ical/missing')->assertNotFound();

    $response = $this->get('/capell/publishing-studio/scheduler/ical/validfeedtoken')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8');

    expect($response->getContent())->toContain('BEGIN:VCALENDAR')
        ->and(publishingStudioTestInstance($token->fresh(), SchedulerIcalToken::class)->last_used_at)->not->toBeNull();

    $etag = $response->baseResponse->headers->get('ETag');

    throw_unless(is_string($etag), RuntimeException::class, 'Expected iCal ETag header.');

    $feedQueries = [];
    DB::listen(static function (QueryExecuted $query) use (&$feedQueries): void {
        if (str_contains($query->sql, 'publishing_scheduler_events')) {
            $feedQueries[] = $query->sql;
        }
    });

    $this->withHeader('If-None-Match', $etag)
        ->get('/capell/publishing-studio/scheduler/ical/validfeedtoken')
        ->assertStatus(304);
    expect($feedQueries)->toBe([]);

    $token->revoked_at = CarbonImmutable::now();
    $token->save();

    $this->get('/capell/publishing-studio/scheduler/ical/validfeedtoken')->assertNotFound();
});

it('sends review reminders once per recipient', function (): void {
    Notification::fake();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01 09:00:00', 'UTC'));

    Permission::findOrCreate(PublishingStudioPermission::ApproveWorkspace->value, 'web');
    $reviewer = $this->createUserWithRole('super_admin')->givePermissionTo(PublishingStudioPermission::ApproveWorkspace->value);
    $signedOff = $this->createUserWithRole('super_admin')->givePermissionTo(PublishingStudioPermission::ApproveWorkspace->value);
    $bystander = User::factory()->create();
    $workspace = Workspace::factory()->inReview()->create(['name' => 'Review campaign']);
    $this->signOff($workspace, $signedOff);
    $event = SchedulerEvent::query()->create([
        'event_type' => SchedulerEventTypeEnum::ReviewReminder,
        'state' => SchedulerEventStateEnum::Scheduled,
        'source_type' => $workspace->getMorphClass(),
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'scheduled_for' => CarbonImmutable::parse('2026-05-01 08:00:00', 'UTC'),
        'idempotency_key' => 'review-reminder',
    ]);

    SendWorkspaceReviewReminderAction::run($event);
    SendWorkspaceReviewReminderAction::run($event);

    Notification::assertSentToTimes($reviewer, WorkspaceReviewReminderNotification::class, 1);
    Notification::assertNotSentTo($signedOff, WorkspaceReviewReminderNotification::class);
    Notification::assertNotSentTo($bystander, WorkspaceReviewReminderNotification::class);
});

it('throttles anonymous calendar feed requests including invalid tokens', function (): void {
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->get('/capell/publishing-studio/scheduler/ical/ratelimitprobe')->assertNotFound();
    }
    $this->get('/capell/publishing-studio/scheduler/ical/ratelimitprobe')
        ->assertStatus(429)
        ->assertHeader('Retry-After');
});

it('serves the calendar feed again from a cache that keeps no objects', function (): void {
    LaravelDefaultCache::use();
    $token = SchedulerIcalToken::query()->create([
        'token_hash' => hash('sha256', 'feedtoken'),
        'scope' => SchedulerIcalFeedScopeEnum::Mine,
        'owner_type' => 'editor',
        'owner_id' => 1,
    ]);

    $first = ResolveSchedulerIcalFeedAction::run($token);

    expect($first->body)->toContain('BEGIN:VCALENDAR')
        ->and(ResolveSchedulerIcalFeedAction::run($token))->toEqual($first);
});
