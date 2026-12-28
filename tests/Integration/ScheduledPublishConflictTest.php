<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\ScheduledPublishConflictNotification;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    Notification::fake();
    Role::findOrCreate('super_admin');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
});

/** @return array{workspace: Workspace, page: Page, scheduler: User} */
function scheduledDraftOverChangedLive(): array
{
    $scheduler = User::factory()->createOne();
    $scheduler->assignRole('super_admin');
    $scheduler->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);

    $page = Page::factory()->create(['name' => 'Opening hours']);
    $workspace = Workspace::factory()->approved()->create(['name' => 'Summer hours']);
    (new CopyOnWriteAction)->cloneForEdit($page->fresh()->fill(['name' => 'Summer opening hours']), $workspace);
    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), $scheduler);
    DB::table($page->getTable())->where('id', $page->id)->update(['name' => 'Corrected hours']);

    return ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler];
}

function publishEventOf(Workspace $workspace): SchedulerEvent
{
    return SchedulerEvent::query()->where('workspace_id', $workspace->id)->where('event_type', SchedulerEventTypeEnum::Publish->value)->latest('id')->firstOrFail();
}

it('tells the person who scheduled it once, and does not try again, when live changed since the draft was started', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = scheduledDraftOverChangedLive();

    foreach (range(1, 6) as $hours) {
        $this->travel(2)->hours();
        RunDueSchedulerEventsAction::run();
    }

    $event = publishEventOf($workspace);

    expect($event->state)->toBe(SchedulerEventStateEnum::SkippedStale)
        ->and($event->failure_count)->toBe(0)
        ->and($event->last_failure_message)->toContain('Page “Summer opening hours”')
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and(DB::table($page->getTable())->where('id', $page->id)->value('name'))->toBe('Corrected hours');

    Notification::assertSentToTimes($scheduler, ScheduledPublishConflictNotification::class, 1);
    Notification::assertSentTo($scheduler, ScheduledPublishConflictNotification::class, static function (ScheduledPublishConflictNotification $notification) use ($scheduler): bool {
        $mail = $notification->toMail($scheduler);
        $text = implode(' ', $mail->introLines);

        expect($mail->subject)->toContain('Summer hours')
            ->and($text)->toContain('Page “Summer opening hours”')
            ->and($text)->toContain('Cancel schedule')
            ->and($text)->toContain('Publish')
            ->and($notification->via($scheduler))->toBe(['mail']);

        return true;
    });
});

it('can be scheduled again after the schedule was cancelled', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = scheduledDraftOverChangedLive();
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    (new SchedulePublishAction)->unschedule($workspace->refresh(), $scheduler);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);

    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), $scheduler);

    expect(publishEventOf($workspace)->state)->toBe(SchedulerEventStateEnum::Scheduled);
});

it('sends nothing when workspace notifications are switched off', function (): void {
    config()->set('capell.publishing-studio.notifications.enabled', false);
    ['workspace' => $workspace] = scheduledDraftOverChangedLive();
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect(publishEventOf($workspace)->state)->toBe(SchedulerEventStateEnum::SkippedStale);
    Notification::assertNothingSentTo(User::query()->get());
});
