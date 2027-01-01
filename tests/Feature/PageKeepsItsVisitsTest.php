<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Data\Activity\ActivityRangeData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\Support\Upgrade\JoinPageVisitsUpgradeStep;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);

    Role::findOrCreate('super_admin');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
    $actor = $this->createUser();
    $actor->assignRole('super_admin');
    $actor->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);
    $this->actingAs($actor);

    CarbonImmutable::setTestNow('2026-11-10 09:00:00 UTC');
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function pageWithVisits(): Page
{
    return Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subYear()]);
}

/** The address record a visit to the page is counted on now. */
function liveAddressOf(Page $page): PageUrl
{
    $live = Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->sole();

    return PageUrl::query()->where('pageable_id', $live->getKey())->where('pageable_type', $live->getMorphClass())->whereNull('type')->sole();
}

function countVisits(Page $page, int $views, string $at, string $click = '/contact'): void
{
    $address = liveAddressOf($page);

    foreach ([[ActivityBucketSubjectEnum::PageView, (string) $address->id], [ActivityBucketSubjectEnum::Click, $address->id . ' ' . $click]] as [$type, $key]) {
        ActivityBucket::query()->create([
            'site_id' => $address->site_id,
            'language' => Language::query()->findOrFail($address->language_id)->code,
            'subject_type' => $type,
            'subject_key' => $key,
            'bucket_started_at' => CarbonImmutable::parse($at . ' UTC'),
            'count' => $views,
        ]);
    }
}

/** Saves a staged copy from the page editor, as people do, and lets the workspace be published. */
function stagedCopyWithVisits(Page $page): Workspace
{
    $live = Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->sole();
    Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])->callAction('saveAsDraft', data: ['location' => 'new'])->assertHasNoActionErrors();
    $workspace = Workspace::query()->latest('id')->firstOrFail();
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return $workspace->refresh();
}

function publishCopyWithVisits(Workspace $workspace): Version
{
    return resolve(Publisher::class)->publish($workspace, auth()->user(), bypassWindow: true, bypassChecks: true);
}

function visitsBetween(Page $page, string $firstDay, string $lastDay): ActivityRangeData
{
    return resolve(ReadActivityRangeAction::class)->execute([(int) $page->site_id], null, CarbonImmutable::parse($firstDay . ' UTC'), CarbonImmutable::parse($lastDay . ' UTC'), 10);
}

it('keeps the visits of a page when its staged copy goes live', function (): void {
    $page = pageWithVisits();
    countVisits($page, 30, '2026-11-08 10:00:00');
    countVisits($page, 30, '2026-11-09 10:00:00');
    // One of the days is counted up already, the other is not.
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-08');
    $before = liveAddressOf($page)->id;

    publishCopyWithVisits(stagedCopyWithVisits($page));

    $now = liveAddressOf($page)->id;
    countVisits($page, 60, '2026-11-10 09:00:00');

    expect($now)->not->toBe($before)
        ->and(visitsBetween($page, '2026-11-08', '2026-11-10')->topPages)->toBe([['pageUrlId' => $now, 'count' => 120]])
        ->and(visitsBetween($page, '2026-11-08', '2026-11-10')->topClicks)->toBe([['pageUrlId' => $now, 'name' => '/contact', 'count' => 120]]);
});

it('does not call a page trending because its staged copy went live', function (): void {
    $page = pageWithVisits();
    countVisits($page, 30, '2026-11-09 10:00:00');

    publishCopyWithVisits(stagedCopyWithVisits($page));
    countVisits($page, 30, '2026-11-10 09:00:00');

    expect(visitsBetween($page, '2026-11-09', '2026-11-10')->topPages)->toBe([['pageUrlId' => liveAddressOf($page)->id, 'count' => 60]])
        ->and(visitsBetween($page, '2026-11-10', '2026-11-10')->trendingPages)->toBe([]);
});

it('gives the visits back to the earlier copy when the release is rolled back', function (): void {
    $page = pageWithVisits();
    $first = publishCopyWithVisits(stagedCopyWithVisits($page));
    countVisits($page, 30, '2026-11-08 10:00:00');
    $second = publishCopyWithVisits(stagedCopyWithVisits($page));
    countVisits($page, 20, '2026-11-09 10:00:00');

    new Rollback()->rollbackTo($first, auth()->user());
    countVisits($page, 10, '2026-11-10 09:00:00');

    expect(visitsBetween($page, '2026-11-08', '2026-11-10')->topPages)->toBe([['pageUrlId' => liveAddressOf($page)->id, 'count' => 60]]);

    new Rollback()->rollbackTo($second, auth()->user());

    expect(visitsBetween($page, '2026-11-08', '2026-11-10')->topPages)->toBe([['pageUrlId' => liveAddressOf($page)->id, 'count' => 60]])
        ->and(ActivityBucket::query()->sum('count'))->toEqual(120);
});

it('keeps the visits when a schedule publishes the staged copy', function (): void {
    $page = pageWithVisits();
    countVisits($page, 30, '2026-11-09 10:00:00');
    $before = liveAddressOf($page)->id;
    new SchedulePublishAction()->schedule(stagedCopyWithVisits($page), CarbonImmutable::now()->addMinute(), auth()->user(), 'At nine.');

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
    RunDueSchedulerEventsAction::run();

    expect(liveAddressOf($page)->id)->not->toBe($before)
        ->and(visitsBetween($page, '2026-11-09', '2026-11-10')->topPages)->toBe([['pageUrlId' => liveAddressOf($page)->id, 'count' => 30]]);
});

it('keeps the visits when the staged copy has another address', function (): void {
    $page = pageWithVisits();
    countVisits($page, 30, '2026-11-09 10:00:00');
    $workspace = stagedCopyWithVisits($page);
    $copy = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole();
    PageUrl::query()->withoutGlobalScopes()->where('pageable_id', $copy->getKey())->where('workspace_id', $workspace->id)->sole()->forceFill(['url' => '/new-hours'])->saveQuietly();

    publishCopyWithVisits($workspace);

    expect(liveAddressOf($page)->url)->toBe('/new-hours')
        ->and(visitsBetween($page, '2026-11-09', '2026-11-10')->topPages)->toBe([['pageUrlId' => liveAddressOf($page)->id, 'count' => 30]]);
});

it('keeps how often a redirect was followed when a staged copy goes live', function (): void {
    $page = pageWithVisits();
    $address = liveAddressOf($page);
    $redirect = PageUrl::factory()->create([
        'site_id' => $address->site_id, 'language_id' => $address->language_id, 'pageable_type' => $address->pageable_type, 'pageable_id' => $address->pageable_id,
        'url' => '/old-hours', 'type' => UrlTypeEnum::Redirect, 'hit_count' => 4,
    ]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->id, 'day' => '2026-11-08', 'hits' => 4]);
    $workspace = stagedCopyWithVisits($page);
    // Followed once more while the copy waits.
    $redirect->newQuery()->whereKey($redirect->id)->update(['hit_count' => 5, 'last_hit_at' => now()]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->id, 'day' => '2026-11-10', 'hits' => 1]);

    publishCopyWithVisits($workspace);

    $now = PageUrl::query()->where('url', '/old-hours')->sole();
    expect($now->id)->not->toBe($redirect->id)
        ->and((int) $now->hit_count)->toBe(5)
        ->and($now->last_hit_at)->not->toBeNull()
        ->and((int) RedirectHitDay::query()->where('page_url_id', $now->id)->sum('hits'))->toBe(5);
});

/** Leaves the visits where releases before this one left them: on the records that are off live. */
function splitVisits(Page $page): void
{
    $old = liveAddressOf($page)->id;
    countVisits($page, 30, '2026-11-08 10:00:00');
    countVisits($page, 5, '2026-11-09 10:00:00');
    publishCopyWithVisits(stagedCopyWithVisits($page));
    $new = liveAddressOf($page)->id;

    foreach ([(string) $new => (string) $old, $new . ' /contact' => $old . ' /contact'] as $from => $to) {
        ActivityBucket::query()->where('subject_key', (string) $from)->update(['subject_key' => $to]);
    }

    // The page was published in the middle of a day, so both records have a count for it.
    countVisits($page, 7, '2026-11-09 10:00:00');
    countVisits($page, 8, '2026-11-09 15:00:00');
}

function joinVisits(): void
{
    expect(resolve(JoinPageVisitsUpgradeStep::class)->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: [])))->toBeTrue();
}

it('joins the visits that earlier releases split, and running it again changes nothing', function (): void {
    $page = pageWithVisits();
    $other = Page::factory()->site($page->site)->withTranslations()->create(['name' => 'Prices', 'visible_from' => now()->subYear()]);
    countVisits($other, 11, '2026-11-08 10:00:00');
    splitVisits($page);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-08');
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-09');

    joinVisits();
    joinVisits();

    $address = liveAddressOf($page)->id;
    $counts = visitsBetween($page, '2026-11-08', '2026-11-10');
    expect($counts->topPages)->toBe([['pageUrlId' => $address, 'count' => 50], ['pageUrlId' => liveAddressOf($other)->id, 'count' => 11]])
        ->and($counts->topClicks[0])->toBe(['pageUrlId' => $address, 'name' => '/contact', 'count' => 50])
        // The raw counts say the same, or counting the day again would split them once more.
        ->and((int) ActivityBucket::query()->where('subject_key', (string) $address)->sum('count'))->toBe(50)
        ->and((int) ActivitySubjectDay::query()->where('subject_key', (string) $address)->where('day', '2026-11-09')->sum('count'))->toBe(20);
});

it('leaves visits alone where nothing proves that the copies are one page', function (): void {
    $page = pageWithVisits();
    splitVisits($page);
    // Two records with one uuid and no release that says one took the other's place.
    PublishingRevision::query()->delete();
    $before = ActivityBucket::query()->orderBy('id')->get(['subject_key', 'count'])->toArray();

    joinVisits();

    expect(ActivityBucket::query()->orderBy('id')->get(['subject_key', 'count'])->toArray())->toBe($before);
});

it('leaves visits alone when the page has no address in that language any more', function (): void {
    $page = pageWithVisits();
    splitVisits($page);
    liveAddressOf($page)->forceFill(['language_id' => Language::factory()->create()->id])->saveQuietly();
    $before = ActivityBucket::query()->orderBy('id')->get(['subject_key', 'count'])->toArray();

    joinVisits();

    expect(ActivityBucket::query()->orderBy('id')->get(['subject_key', 'count'])->toArray())->toBe($before);
});
