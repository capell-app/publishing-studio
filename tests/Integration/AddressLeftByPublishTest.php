<?php

declare(strict_types=1);

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Support\Facades\DB;

uses(TestingFrontend::class);

/** A draft replaces a page whose address changed on the live site after the draft was made. */
beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    WorkspaceContext::clear();
});

afterEach(function (): void {
    WorkspaceContext::clear();
});

function pageAtAddress(Site $site, string $slug): Page
{
    $page = Page::factory()->site($site)->withTranslations($site->language, ['meta' => ['slug' => $slug]])
        ->create(['visible_from' => now()->subYear(), 'visible_until' => null]);
    SetupPageUrlsAction::run($page);

    return $page->refresh();
}

function moveLivePageTo(Page $page, string $slug): void
{
    $page->refresh()->translations()->sole()->update(['meta' => ['slug' => $slug]]);
    SetupPageUrlsAction::run($page->refresh());
}

function copyOfPageIn(Workspace $workspace, Page $page): Page
{
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    throw_unless($copy instanceof Page, RuntimeException::class);
    AnchorStagedPageContentAction::run($page, $copy, $workspace);

    return $copy;
}

function publishOverLive(Workspace $workspace): Version
{
    $rebaser = new Rebaser;

    return (new Publisher)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true, replaceLiveState: $rebaser->liveState($rebaser->analyse($workspace)));
}

/** @return array<string, string|null> the page's live addresses: null for its own, or where a redirect goes */
function liveAddressesOf(Page $page): array
{
    return PageUrl::query()->withoutGlobalScopes()->where('workspace_id', 0)
        ->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->orderBy('url')->get()
        ->mapWithKeys(static fn (PageUrl $url): array => [$url->url => $url->type === UrlTypeEnum::Redirect ? $url->target_url : null])->all();
}

it('sends people from the address that was live until then to the address of the page', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAtAddress($site, 'tides');
    moveLivePageTo($page, 'tide-times');
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $copy = copyOfPageIn($workspace, $page);
    $this->travel(1)->minutes();
    moveLivePageTo($page, 'tide-tables');

    expect(liveAddressesOf($page))->toBe(['/tide-tables' => null, '/tide-times' => '/tide-tables', '/tides' => '/tide-tables']);

    // Whoever publishes can have another workspace open.
    WorkspaceContext::runWith(Workspace::factory()->create(), static fn (): Version => publishOverLive($workspace));

    expect(liveAddressesOf($copy))->toBe(['/tide-tables' => '/tide-times', '/tide-times' => null, '/tides' => '/tide-times']);

    // The page can go back to that address, and nothing leads in a circle.
    moveLivePageTo($copy, 'tide-tables');
    $canonical = PageUrl::query()->withoutGlobalScopes()->where('pageable_id', $copy->id)->where('pageable_type', $copy->getMorphClass())->whereNull('type')->whereNull('deleted_at')->sole();
    expect($canonical->url)->toBe('/tide-tables')
        ->and(liveAddressesOf($copy)['/tide-times'])->toBe('/tide-tables');
});

it('answers a visitor at the address that was live until then with a redirect to the page', function (): void {
    $domain = SiteDomain::factory()->default()->create();
    $page = pageAtAddress($domain->site, 'tide-times');
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    copyOfPageIn($workspace, $page);
    $this->travel(1)->minutes();
    moveLivePageTo($page, 'tide-tables');
    $address = PageUrl::query()->where('pageable_id', $page->id)->where('pageable_type', $page->getMorphClass())->whereNull('type')->sole()->full_url;
    $target = str_replace('tide-tables', 'tide-times', $address);
    $this->get($address)->assertOk();

    publishOverLive($workspace);

    $this->get($address)->assertStatus(301)->assertRedirect($target);
    $this->get($target)->assertOk();
});

it('leaves the address to another page that has it by then', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAtAddress($site, 'tide-times');
    $other = pageAtAddress($site, 'harbour');
    $this->travel(1)->minutes();
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $copy = copyOfPageIn($workspace, $page);
    $otherCopy = copyOfPageIn($workspace, $other);
    $this->travel(1)->minutes();
    moveLivePageTo($page, 'tide-tables');
    // The other page takes that address in the same workspace.
    DB::table((new PageUrl)->getTable())->where('pageable_id', $otherCopy->id)->where('workspace_id', $workspace->id)->update(['url' => '/tide-tables']);

    publishOverLive($workspace);

    expect(liveAddressesOf($copy))->toBe(['/tide-times' => null])
        ->and(liveAddressesOf($otherCopy))->toBe(['/tide-tables' => null]);
});

it('makes no redirect when nothing was left, when the draft changed the address itself, or when the site makes none', function (string $case): void {
    config()->set('capell-redirects.auto_redirects.enabled', $case !== 'the site makes none');
    $site = Site::factory()->withTranslations()->create();
    $page = pageAtAddress($site, 'tide-times');
    $this->travel(1)->minutes();
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $copy = copyOfPageIn($workspace, $page);
    $this->travel(1)->minutes();

    if ($case === 'the draft changed it') {
        DB::table((new PageUrl)->getTable())->where('workspace_id', $workspace->id)->update(['url' => '/tides']);
    }

    if ($case === 'the site makes none') {
        moveLivePageTo($page, 'tide-tables');
    }

    publishOverLive($workspace);

    expect(liveAddressesOf($copy))->toBe([$case === 'the draft changed it' ? '/tides' : '/tide-times' => null]);
})->with(['nothing was left', 'the draft changed it', 'the site makes none']);

it('gives the page its address back when the release is rolled back', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAtAddress($site, 'tide-times');
    $first = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $live = copyOfPageIn($first, $page);
    $before = publishOverLive($first);
    $second = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    copyOfPageIn($second, $live);
    $this->travel(1)->minutes();
    moveLivePageTo($live, 'tide-tables');
    publishOverLive($second);

    (new Rollback)->rollbackTo($before->refresh());

    expect(liveAddressesOf($live))->toBe(['/tide-tables' => null, '/tide-times' => '/tide-tables']);
});
