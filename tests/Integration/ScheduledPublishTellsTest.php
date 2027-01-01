<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\PublishingStudio\Actions\ExpireWorkspacePublicVisibilityAction;
use Capell\PublishingStudio\Actions\ListPublishBlockersAction;
use Capell\PublishingStudio\Actions\RetryMissedPublishAction;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SetWorkspaceSchedulerMetadataAction;
use Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Data\PublishBlockerData;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\ScheduleBlockedException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\ScheduledEventFailedNotification;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\Tests\Fixtures\Autoload\FixtureFailingCheck;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    Notification::fake();
    Role::findOrCreate('super_admin');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
});

function personWhoMayPublish(): User
{
    $person = User::factory()->createOne();
    $person->assignRole('super_admin');
    $person->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);

    return $person;
}

/** @return array{workspace: Workspace, page: Page, scheduler: User} */
function workspaceScheduledInAnHour(): array
{
    $workspace = Workspace::factory()->approved()->createOne(['name' => 'Spring programme']);
    $page = Page::withoutEvents(fn (): Page => Page::factory()->createOne(['name' => 'Spring', 'workspace_id' => $workspace->id]));
    $scheduler = personWhoMayPublish();

    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), $scheduler);

    return ['workspace' => $workspace->refresh(), 'page' => $page, 'scheduler' => $scheduler];
}

function schedulerEventOf(Workspace $workspace, SchedulerEventTypeEnum $type = SchedulerEventTypeEnum::Publish): SchedulerEvent
{
    return SchedulerEvent::query()->where('workspace_id', $workspace->id)->where('event_type', $type->value)->latest('id')->firstOrFail();
}

it('refuses a schedule the checks would stop, and names what they found', function (): void {
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);
    $workspace = Workspace::factory()->approved()->createOne();

    try {
        (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), personWhoMayPublish());
        $this->fail('The schedule was accepted.');
    } catch (ScheduleBlockedException $blocked) {
        expect($blocked->blockers)->toHaveCount(1)
            ->and($blocked->blockers[0]->message)->toBe('oh no something broke');
    }

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($workspace->publish_at)->toBeNull()
        ->and(SchedulerEvent::query()->count())->toBe(0);
});

it('tells the person who scheduled it once, however often the scheduler tries, and no longer calls it scheduled', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);

    foreach (range(1, 6) as $try) {
        $this->travel(2)->hours();
        RunDueSchedulerEventsAction::run();
    }

    expect(schedulerEventOf($workspace)->failure_count)->toBe(5)
        ->and($workspace->refresh()->didNotGoLive())->toBeTrue()
        ->and($workspace->statusLabel())->toBe('Did not go live')
        ->and(Workspace::query()->whichDidNotGoLive()->pluck('id')->all())->toBe([$workspace->id])
        ->and(Workspace::query()->stillScheduled()->count())->toBe(0);

    Notification::assertSentToTimes($scheduler, ScheduledEventFailedNotification::class, 1);
    Notification::assertSentToTimes($scheduler, DatabaseNotification::class, 1);
    Notification::assertSentTo($scheduler, ScheduledEventFailedNotification::class, function (ScheduledEventFailedNotification $notification) use ($scheduler): bool {
        $mail = $notification->toMail($scheduler);

        expect($mail->subject)->toBe('Did not go live: Spring programme')
            ->and(implode(' ', $mail->introLines))->toContain('nothing was published')
            ->and(implode(' ', $mail->introLines))->toContain('oh no something broke');

        return true;
    });
});

it('keeps an error nobody wrote for a reader out of the message', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    config()->set('capell.publishing-studio.publish_checks', ['Capell\\NoSuchCheck']);
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace)->last_failure_message)->toContain('NoSuchCheck');
    Notification::assertSentTo($scheduler, ScheduledEventFailedNotification::class, static fn (ScheduledEventFailedNotification $notification): bool => ! str_contains($notification->failure->reason, 'NoSuchCheck')
        && str_contains($notification->failure->reason, 'error log'));
});

it('says so when the workspace was changed after it was scheduled', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $this->travel(10)->minutes();
    $workspace->update(['description' => 'New words']);
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect($workspace->refresh()->didNotGoLive())->toBeTrue();
    Notification::assertSentTo($scheduler, ScheduledEventFailedNotification::class, static fn (ScheduledEventFailedNotification $notification): bool => str_contains($notification->failure->reason, 'changed after it was scheduled'));
});

it('stops calling a workspace scheduled when the scheduler never ran', function (): void {
    ['workspace' => $workspace] = workspaceScheduledInAnHour();

    $this->travel(61)->minutes();
    expect($workspace->refresh()->didNotGoLive())->toBeFalse()
        ->and(Workspace::query()->stillScheduled()->count())->toBe(1);

    $this->travel(10)->minutes();
    expect($workspace->refresh()->didNotGoLive())->toBeTrue()
        ->and(Workspace::query()->whichDidNotGoLive()->count())->toBe(1);
});

it('still calls a workspace scheduled that waits for the release window', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    config()->set('capell.publishing-studio.release_windows', ['enabled' => true, 'timezone' => 'UTC', 'windows' => []]);
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace)->state)->toBe(SchedulerEventStateEnum::SkippedReleaseWindow)
        ->and($workspace->refresh()->didNotGoLive())->toBeFalse()
        ->and(Workspace::query()->stillScheduled()->count())->toBe(1);
    Notification::assertNothingSentTo($scheduler);
});

it('publishes it when somebody tries again after the cause is put right, also when it was changed in the meantime', function (): void {
    ['workspace' => $workspace, 'page' => $page] = workspaceScheduledInAnHour();
    $this->travel(10)->minutes();
    $workspace->update(['description' => 'New words']);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    $event = RetryMissedPublishAction::run($workspace->refresh(), personWhoMayPublish());

    expect($event?->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(DB::table($page->getTable())->where('id', $page->id)->where('workspace_id', 0)->exists())->toBeTrue();
});

it('runs the checks and asks for the right to publish when somebody tries again', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(fn () => RetryMissedPublishAction::run($workspace->refresh(), User::factory()->createOne()))->toThrow(AuthorizationException::class);

    $event = RetryMissedPublishAction::run($workspace->refresh(), $scheduler);

    expect($event?->state)->toBe(SchedulerEventStateEnum::Failed)
        ->and($event?->last_failure_message)->toBe('oh no something broke')
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
    Notification::assertSentToTimes($scheduler, ScheduledEventFailedNotification::class, 1);
});

it('does not try again what is not due or has been published', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();

    expect(RetryMissedPublishAction::run($workspace, $scheduler))->toBeNull()
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
});

it('takes a scheduled workspace off the site at its end date after it was published on schedule', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $end = CarbonImmutable::now()->addHours(3)->startOfSecond();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $end], $scheduler);

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and(Page::query()->withoutGlobalScopes()->findOrFail($page->id)->visible_until?->equalTo($end))->toBeTrue();
});

/** @return array{workspace: Workspace, page: Page, scheduler: User, end: CarbonImmutable} */
function publishedOnScheduleWithAnEndDate(): array
{
    $made = workspaceScheduledInAnHour();
    $end = CarbonImmutable::now()->addHours(3)->startOfSecond();
    SetWorkspaceSchedulerMetadataAction::run($made['workspace'], ['unpublish_at' => $end], $made['scheduler']);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(2));
    RunDueSchedulerEventsAction::run();
    expect($made['workspace']->refresh()->status)->toBe(WorkspaceStatusEnum::Published);

    return [...$made, 'end' => $end];
}

function endDateOf(Page $page): ?CarbonImmutable
{
    return Page::query()->withoutGlobalScopes()->findOrFail($page->id)->visible_until?->toImmutable();
}

/** Publishes the page again from a workspace of its own, as a later draft of it does. */
function publishAgain(Page $page): Page
{
    $workspace = Workspace::factory()->approved()->createOne();
    $copy = $page->refresh()->replicate();
    Page::withoutEvents(fn (): bool => $copy->forceFill(['workspace_id' => $workspace->id, 'uuid' => $page->uuid])->save());
    (new Publisher)->publish($workspace);

    return Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

it('takes only its own pages off the site, whatever else is live', function (): void {
    $foreign = Page::withoutEvents(fn (): Page => Page::factory()->createOne());
    $home = Page::withoutEvents(fn (): Page => Page::factory()->home()->createOne());
    expect(Page::query()->withoutGlobalScopes()->homePage()->pluck('id')->all())->toBe([$home->id]);
    ['workspace' => $workspace, 'page' => $page, 'end' => $end] = publishedOnScheduleWithAnEndDate();

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and(endDateOf($page)?->equalTo($end))->toBeTrue()
        ->and(endDateOf($foreign))->toBeNull()
        ->and(endDateOf($home))->toBeNull();
});

it('leaves a page on the site that was published again since, and takes the others off', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $other = Page::withoutEvents(fn (): Page => Page::factory()->createOne(['workspace_id' => $workspace->id]));
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    $live = publishAgain($page);

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($live))->toBeNull()
        ->and(endDateOf($other))->not->toBeNull()
        ->and(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Executed);
});

it('does nothing and troubles nobody when every page was published again since', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = publishedOnScheduleWithAnEndDate();
    $live = publishAgain($page);

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($live))->toBeNull()
        ->and(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->skipped_reason)->toBe('no_page_left');
    Notification::assertNotSentTo($scheduler, ScheduledEventFailedNotification::class);
});

it('leaves a page on the site that a rollback put back to how it was before', function (): void {
    $page = Page::withoutEvents(fn (): Page => Page::factory()->createOne());
    $before = Workspace::factory()->approved()->createOne();
    $copy = $page->replicate();
    Page::withoutEvents(fn (): bool => $copy->forceFill(['workspace_id' => $before->id, 'uuid' => $page->uuid])->save());
    $first = (new Publisher)->publish($before);
    $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();

    $campaign = Workspace::factory()->approved()->createOne();
    $draft = $live->replicate();
    Page::withoutEvents(fn (): bool => $draft->forceFill(['workspace_id' => $campaign->id, 'uuid' => $page->uuid])->save());
    $second = (new Publisher)->publish($campaign);

    (new Rollback)->rollbackTo($first->refresh());
    expect(ExpireWorkspacePublicVisibilityAction::run($campaign->refresh()))->toBe([])
        ->and(endDateOf($live))->toBeNull();

    // Brought back again, it is the campaign's page once more.
    (new Rollback)->rollbackTo($second->refresh());
    expect(ExpireWorkspacePublicVisibilityAction::run($campaign->refresh()))->not->toBe([]);
});

it('no longer gives visitors the stored copy of a page after its end date, and keeps that of the home page', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    // The files carry the real time, and the test runs hours ahead of it.
    config()->set('capell-html-cache.filesystem_ttl_seconds', 86400);
    $home = Page::withoutEvents(fn (): Page => Page::factory()->home()->createOne());
    ['page' => $page] = publishedOnScheduleWithAnEndDate();
    $domain = SiteDomain::factory()->site(Site::factory()->createOne())->createOne(['scheme' => 'https', 'domain' => 'stored.example', 'path' => null]);
    $addresses = ['spring' => $page, 'start' => $home];

    foreach ($addresses as $path => $shown) {
        Route::middleware(HtmlCacheMiddleware::class)->domain('stored.example')->get('/' . $path, static function () use ($shown): Response {
            abort_if(endDateOf($shown)?->isPast() === true, 404);

            return response('<html><body>Online</body></html>', 200, ['Content-Type' => 'text/html']);
        });
        $url = 'https://stored.example/' . $path;
        $this->get($url)->assertOk();
        CachedModelUrl::query()->create([
            'url' => $url,
            'url_hash' => CachedModelUrl::hashUrl($url),
            'path' => '/' . $path,
            'site_id' => $domain->site_id,
            'site_domain_id' => $domain->id,
            'cacheable_type' => $shown->getMorphClass(),
            'cacheable_id' => $shown->getKey(),
        ]);
        $this->get($url)->assertOk()->assertHeader('X-Frontend-Cache', 'HIT');
    }

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    $this->get('https://stored.example/spring')->assertNotFound();
    $this->get('https://stored.example/start')->assertOk()->assertHeader('X-Frontend-Cache', 'HIT');
});

it('gives a page in the bin its end date too, so restoring it later does not put it online for good', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'end' => $end] = publishedOnScheduleWithAnEndDate();
    Page::query()->withoutGlobalScopes()->findOrFail($page->id)->delete();

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    Page::query()->withoutGlobalScopes()->findOrFail($page->id)->restore();

    expect(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->skipped_reason)->toBe('no_page_left')
        ->and(Page::query()->withoutGlobalScopes()->findOrFail($page->id)->trashed())->toBeFalse()
        ->and(endDateOf($page)?->equalTo($end))->toBeTrue();
});

it('keeps the end date of a page that a rollback brings back after it, and never sets one on a home page', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $home = Page::withoutEvents(fn (): Page => Page::factory()->home()->createOne(['workspace_id' => $workspace->id]));
    $end = CarbonImmutable::now()->addHours(3)->startOfSecond();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => $end], $scheduler);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    $version = $workspace->refresh()->publishedVersion()->sole();
    $newer = [publishAgain($page), publishAgain($home)];

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    expect(array_map(endDateOf(...), $newer))->toBe([null, null]);

    (new Rollback)->rollbackTo($version);

    expect(Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereKey([$page->id, $home->id])->count())->toBe(2)
        ->and(endDateOf($page)?->equalTo($end))->toBeTrue()
        ->and(endDateOf($home))->toBeNull();
});

it('takes nothing off the site when nothing records which pages the workspace published', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler] = publishedOnScheduleWithAnEndDate();
    PublishingRevision::query()->delete();

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($page))->toBeNull()
        ->and(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Failed);
    Notification::assertSentTo($scheduler, ScheduledEventFailedNotification::class, static fn (ScheduledEventFailedNotification $notification): bool => str_contains($notification->failure->reason, 'does not know which pages'));
});

it('still refuses to take a home page off the site that the workspace itself published', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $home = Page::withoutEvents(fn (): Page => Page::factory()->home()->createOne(['workspace_id' => $workspace->id]));
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($home))->toBeNull()
        ->and(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Failed);
});

it('keeps to an end date that was put off after publishing, also when the first one had failed', function (): void {
    ['workspace' => $workspace, 'page' => $page, 'scheduler' => $scheduler, 'end' => $end] = publishedOnScheduleWithAnEndDate();
    $later = $end->addDay();
    // No screen offers this for a published workspace, but an application may do it.
    $workspace->update(['unpublish_at' => $later]);
    SyncWorkspaceSchedulerEventsAction::run($workspace, actor: $scheduler, explicitEventTypes: [SchedulerEventTypeEnum::Unpublish]);
    $first = SchedulerEvent::query()->where('workspace_id', $workspace->id)->where('event_type', SchedulerEventTypeEnum::Unpublish->value)->oldest('id')->firstOrFail();
    $first->forceFill(['state' => SchedulerEventStateEnum::Failed, 'next_attempt_at' => null])->save();

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($page))->toBeNull();
    Notification::assertNotSentTo($scheduler, ScheduledEventFailedNotification::class);

    $this->travel(1)->days();
    RunDueSchedulerEventsAction::run();

    expect(endDateOf($page)?->equalTo($later))->toBeTrue();
});

it('takes nothing off the site for a workspace that never went live', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);
    $this->travel(4)->hours();
    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->skipped_reason)->toBe('not_published');
});

it('goes live on Try again once a passed end date is put off', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    $this->travel(4)->hours();
    RunDueSchedulerEventsAction::run();
    expect(schedulerEventOf($workspace)->skipped_reason)->toBe('unpublish_date_passed');

    SetWorkspaceSchedulerMetadataAction::run($workspace->refresh(), ['unpublish_at' => CarbonImmutable::now()->addDay()], $scheduler);

    $event = RetryMissedPublishAction::run($workspace->refresh(), $scheduler);

    expect($event?->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
});

it('tells whoever made the workspace, and the person who scheduled it, when the right to publish was taken from them', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    $maker = User::factory()->createOne();
    DB::table($workspace->getTable())->where('id', $workspace->id)->update(['created_by' => $maker->id]);
    SchedulerEvent::query()->update(['owner_type' => null, 'owner_id' => null]);
    $scheduler->syncRoles([]);
    $scheduler->syncPermissions([]);
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect(schedulerEventOf($workspace)->skipped_reason)->toBe('actor_publish_permission_revoked');
    Notification::assertSentToTimes($maker, ScheduledEventFailedNotification::class, 1);
    Notification::assertSentToTimes($scheduler, ScheduledEventFailedNotification::class, 1);
});

it('counts a publish as done when only a later step fails', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    Event::listen(WorkspaceStateChanged::class, static fn (): never => throw new RuntimeException('A listener failed.'));
    $this->travel(2)->hours();

    RunDueSchedulerEventsAction::run();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(schedulerEventOf($workspace)->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and(schedulerEventOf($workspace)->failure_count)->toBe(0);
    Notification::assertNothingSentTo($scheduler);
});

it('lists only what stops the publish, and no warning of the same check', function (): void {
    $workspace = Workspace::factory()->approved()->createOne();
    $result = new PublishCheckResult('seo_meta', 'SEO', PublishCheckSeverity::Error, ['Stops it', 'Only a warning'], [['model' => 'Page'], ['model' => 'Page']], blocking: [0]);

    expect(array_map(static fn (PublishBlockerData $blocker): string => $blocker->message, ListPublishBlockersAction::run($workspace, [$result])))->toBe(['Stops it']);
});

it('tells the person who set the end date when the pages could not be taken off the site', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    DB::listen(static function (QueryExecuted $query): void {
        throw_if(str_starts_with($query->sql, 'update') && str_contains($query->sql, 'visible_until'), RuntimeException::class, 'The database went away.');
    });

    foreach (range(1, 3) as $try) {
        $this->travel(2)->hours();
        RunDueSchedulerEventsAction::run();
    }

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(schedulerEventOf($workspace, SchedulerEventTypeEnum::Unpublish)->state)->toBe(SchedulerEventStateEnum::Failed);
    Notification::assertSentToTimes($scheduler, ScheduledEventFailedNotification::class, 1);
    Notification::assertSentTo($scheduler, ScheduledEventFailedNotification::class, static fn (ScheduledEventFailedNotification $notification): bool => $notification->failure->title === 'Still online: Spring programme');
});

it('does not publish after the end date has passed', function (): void {
    ['workspace' => $workspace, 'scheduler' => $scheduler] = workspaceScheduledInAnHour();
    SetWorkspaceSchedulerMetadataAction::run($workspace, ['unpublish_at' => CarbonImmutable::now()->addHours(3)], $scheduler);
    config()->set('capell.publishing-studio.publish_checks', [FixtureFailingCheck::class]);
    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    $this->travel(2)->hours();
    config()->set('capell.publishing-studio.publish_checks', []);
    RunDueSchedulerEventsAction::run();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled)
        ->and($workspace->didNotGoLive())->toBeTrue()
        ->and(schedulerEventOf($workspace)->skipped_reason)->toBe('unpublish_date_passed');
});
