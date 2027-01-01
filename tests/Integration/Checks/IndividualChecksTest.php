<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Integration\Checks;

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Checks\AccessibilityCheck;
use Capell\PublishingStudio\Checks\BrokenLinkCheck;
use Capell\PublishingStudio\Checks\MissingAltTextCheck;
use Capell\PublishingStudio\Checks\PublishCheck;
use Capell\PublishingStudio\Checks\PublishCheckPipeline;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\CompareVersionPage;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** A page of a workspace with the text an editor wrote, on a site with the live addresses /about-us and /blog/tags/*. */
function plannedPageWithText(Workspace $workspace, string $text): Page
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->create();
    $livePage = Page::factory()->site($site)->create();

    foreach (['/about-us', '/blog/tags/*'] as $url) {
        PageUrl::query()->create(['site_id' => $site->id, 'language_id' => $language->id, 'pageable_type' => $livePage->getMorphClass(), 'pageable_id' => $livePage->id, 'url' => $url]);
    }

    return WorkspaceContext::runWith($workspace, static function () use ($site, $language, $text): Page {
        $page = Page::factory()->site($site)->create(['name' => 'Spring programme']);
        Translation::factory()->translatable($page)->language($language)->create(['content' => $text]);

        return $page;
    });
}

/** The same planned page with other words in a second language. */
function plannedPageInGerman(Workspace $workspace, Page $page, string $text): void
{
    WorkspaceContext::runWith($workspace, static fn (): Translation => Translation::factory()->translatable($page)
        ->language(Language::factory()->create(['name' => 'German', 'code' => 'de']))
        ->create(['content' => $text]));
}

function someoneWhoMayPublish(): User
{
    Role::findOrCreate('super_admin');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
    $person = User::factory()->createOne();
    $person->assignRole('super_admin');
    $person->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);

    return $person;
}

it('reads the pages of a workspace together, also when they belong to different sites', function (): void {
    // Bug caught: each page fetched its own site, which fails where lazy loading is refused and is slow elsewhere.
    $workspace = Workspace::factory()->create();
    plannedPageWithText($workspace, '<p><a href="/about-us">About us</a></p>');
    $secondSite = Site::factory()->create();
    WorkspaceContext::runWith($workspace, static function () use ($secondSite): void {
        $page = Page::factory()->site($secondSite)->create(['name' => 'Autumn programme']);
        Translation::factory()->translatable($page)->language($secondSite->language)->create(['content' => '<p><img src="/a.jpg"> <a href="/nowhere">Dates</a></p>']);
    });

    expect((new BrokenLinkCheck)->run($workspace)->messages)->toHaveCount(1)
        ->and((new MissingAltTextCheck)->run($workspace)->messages)->toHaveCount(1)
        ->and((new AccessibilityCheck)->run($workspace)->messages)->toBe([]);
});

it('asks only for columns that exist', function (): void {
    $workspace = Workspace::factory()->create();
    plannedPageWithText($workspace, '<p>Welcome</p>');
    $schema = DB::connection()->getSchemaBuilder();
    $missing = [];
    $note = static function (string $table, string|array $columns) use ($schema, &$missing): bool {
        $absent = array_diff((array) $columns, $schema->getColumnListing($table));
        array_push($missing, ...array_map(static fn (string $column): string => $table . '.' . $column, array_values($absent)));

        return $absent === [];
    };
    Schema::swap(Mockery::mock($schema)->makePartial());
    Schema::shouldReceive('hasColumn')->andReturnUsing($note);
    Schema::shouldReceive('hasColumns')->andReturnUsing($note);
    $checked = 0;

    foreach (File::files(dirname(__DIR__, 3) . '/src/Checks') as $file) {
        $class = 'Capell\\PublishingStudio\\Checks\\' . $file->getFilenameWithoutExtension();

        if (is_subclass_of($class, PublishCheck::class)) {
            resolve($class)->run($workspace);
            $checked++;
        }
    }

    expect($missing)->toBe([])->and($checked)->toBeGreaterThanOrEqual(4);
});

// ---------------------------------------------------------------------------
// MissingAltTextCheck
// ---------------------------------------------------------------------------

describe('MissingAltTextCheck', function (): void {
    it('warns about a page with an image that has no alt text, and does not stop it', function (): void {
        $workspace = Workspace::factory()->create();
        plannedPageWithText($workspace, '<p>Some content</p><img src="/photo.jpg"><img src="/ok.jpg" alt="A nice photo">');

        $result = (new MissingAltTextCheck)->run($workspace);

        expect($result->severity)->toBe(PublishCheckSeverity::Warn)
            ->and($result->messages)->toHaveCount(1)
            ->and($result->messages[0])->toContain('Spring programme', '1 image')
            ->and(resolve(PublishCheckPipeline::class)->hasBlockingErrors([$result]))->toBeFalse();
    });

    it('names the language when only the other language lacks the alt text', function (): void {
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<img src="/photo.jpg" alt="A garden">');
        plannedPageInGerman($workspace, $page, '<img src="/photo.jpg">');

        expect((new MissingAltTextCheck)->run($workspace)->messages)->toHaveCount(1)
            ->and((new MissingAltTextCheck)->run($workspace)->messages[0])->toContain('Spring programme (German)');
    });

    it('returns a clean result when all images have alt text', function (): void {
        $workspace = Workspace::factory()->create();
        plannedPageWithText($workspace, '<p>Content</p><img src="/photo.jpg" alt="Descriptive alt text">');

        $result = (new MissingAltTextCheck)->run($workspace);

        expect($result->isClean())->toBeTrue()
            ->and($result->severity)->toBe(PublishCheckSeverity::Info);
    });
});

// ---------------------------------------------------------------------------
// BrokenLinkCheck
// ---------------------------------------------------------------------------

describe('BrokenLinkCheck', function (): void {
    it('warns about a link to an address that does not exist, and lets a release go live that was scheduled before', function (): void {
        config()->set('capell.publishing-studio.release_windows.enabled', false);
        config()->set('capell.publishing-studio.publish_checks', []);

        $person = someoneWhoMayPublish();
        $this->actingAs($person);

        $workspace = Workspace::factory()->approved()->createOne();
        $page = plannedPageWithText($workspace, '<p><a href="/about-us">About</a> <a href="/contcat">Contact</a></p>');
        (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), $person);

        // The update brings the check that finds the link.
        config()->set('capell.publishing-studio.publish_checks', [BrokenLinkCheck::class]);
        $message = __('capell-publishing-studio::workspace.checks.internal_link_missing', ['page' => 'Spring programme', 'url' => '/contcat']);
        $result = (new BrokenLinkCheck)->run($workspace);

        expect($result->severity)->toBe(PublishCheckSeverity::Warn)
            ->and($result->messages)->toBe([$message]);
        livewire(CompareVersionPage::class, ['record' => $workspace->id])->assertOk()->assertSee($message);

        $this->travel(2)->hours();
        RunDueSchedulerEventsAction::run();

        expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
            ->and(DB::table($page->getTable())->where('uuid', $page->uuid)->where('workspace_id', 0)->exists())->toBeTrue();
    });

    it('accepts a schedule for a page with a dead link', function (): void {
        config()->set('capell.publishing-studio.release_windows.enabled', false);
        config()->set('capell.publishing-studio.publish_checks', [BrokenLinkCheck::class]);

        $person = someoneWhoMayPublish();
        $workspace = Workspace::factory()->approved()->createOne();
        plannedPageWithText($workspace, '<p><a href="/contcat">Contact</a></p>');

        (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), $person);

        expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Scheduled);
    });

    it('lets a link pass that a visitor can follow', function (string $link): void {
        Route::get('/basket', static fn (): string => 'basket');
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<p><a href="' . $link . '">Read more</a></p>');
        SiteDomain::factory()->create(['site_id' => $page->site_id, 'path' => '/en']);
        WorkspaceContext::runWith($workspace, static fn (): PageUrl => PageUrl::query()->create([
            'site_id' => $page->site_id,
            'language_id' => $page->site?->language_id,
            'pageable_type' => $page->getMorphClass(),
            'pageable_id' => $page->id,
            'url' => '/spring',
        ]));

        $result = (new BrokenLinkCheck)->run($workspace);

        expect($result->messages)->toBe([])
            ->and($result->isClean())->toBeTrue()
            ->and($result->severity)->toBe(PublishCheckSeverity::Info);
    })->with([
        'a live page' => ['/about-us'],
        'a place on a live page' => ['/about-us/?from=spring&amp;to=summer#team'],
        'a page below the path of its domain' => ['/en/about-us'],
        'a page of the same workspace' => ['/spring'],
        'a list that takes any ending' => ['/blog/tags/garden'],
        'a route of the application' => ['/basket'],
        'a file' => ['/storage/brochure.pdf'],
        'a page in capital letters' => ['/About-Us'],
        'a page below the path of its domain in capital letters' => ['/EN/about-us'],
        'the second page of a list' => ['/about-us/page/2'],
        'a date of an event' => ['/about-us/2026-05-01'],
        'another site' => ['https://example.com/missing'],
        'another site without its scheme' => ['//example.com/missing'],
    ]);

    it('lets a link pass to a page that another workspace has planned', function (): void {
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<p><a href="/summer">Summer</a></p>');
        WorkspaceContext::runWith(Workspace::factory()->create(), static function () use ($page): void {
            $summer = Page::factory()->create(['site_id' => $page->site_id, 'name' => 'Summer']);
            PageUrl::query()->create([
                'site_id' => $page->site_id,
                'language_id' => $page->site?->language_id,
                'pageable_type' => $summer->getMorphClass(),
                'pageable_id' => $summer->id,
                'url' => '/summer',
            ]);
        });

        expect((new BrokenLinkCheck)->run($workspace)->messages)->toBe([]);
    });

    it('lets a link pass to another site below a path of the same domain, and still finds a dead one there', function (): void {
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<p><a href="/shop/stoves">Stoves</a> <a href="/shop/stvoes">Typo</a></p>');
        $language = Language::query()->findOrFail($page->site?->language_id);
        SiteDomain::factory()->create(['site_id' => $page->site_id, 'language_id' => $language->id, 'domain' => 'example.test', 'path' => null]);
        $shop = Site::factory()->language($language)->create();
        SiteDomain::factory()->create(['site_id' => $shop->id, 'language_id' => $language->id, 'domain' => 'example.test', 'path' => '/shop']);
        $stoves = Page::factory()->site($shop)->create();
        PageUrl::query()->create(['site_id' => $shop->id, 'language_id' => $language->id, 'pageable_type' => $stoves->getMorphClass(), 'pageable_id' => $stoves->id, 'url' => '/stoves']);

        $messages = (new BrokenLinkCheck)->run($workspace)->messages;

        expect($messages)->toHaveCount(1)
            ->and($messages[0])->toContain('/shop/stvoes');
    });

    it('lets a link pass to a route that answers only on the domain of the site', function (): void {
        Route::domain('example.test')->get('/members-only', static fn (): string => 'members');
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<p><a href="/members-only">Members</a></p>');
        SiteDomain::factory()->create(['site_id' => $page->site_id, 'domain' => 'example.test', 'path' => null]);

        expect((new BrokenLinkCheck)->run($workspace)->messages)->toBe([]);
    });

    it('does not read a link in HTML that the page shows as an example', function (): void {
        $workspace = Workspace::factory()->create();
        plannedPageWithText($workspace, '<pre><code>&lt;a href="/contcat"&gt;Contact&lt;/a&gt;</code></pre>');

        expect((new BrokenLinkCheck)->run($workspace)->messages)->toBe([]);
    });
});

// ---------------------------------------------------------------------------
// AccessibilityCheck
// ---------------------------------------------------------------------------

describe('AccessibilityCheck', function (): void {
    it('warns about a link that nobody can read, and does not stop the page', function (string $text, string $issue): void {
        $workspace = Workspace::factory()->create();
        plannedPageWithText($workspace, $text);

        $result = (new AccessibilityCheck)->run($workspace);

        expect($result->severity)->toBe(PublishCheckSeverity::Warn)
            ->and($result->messages)->toHaveCount(1)
            ->and($result->messages[0])->toContain('Spring programme', $issue)
            ->and(resolve(PublishCheckPipeline::class)->hasBlockingErrors([$result]))->toBeFalse();
    })->with([
        'a link without words' => ['<a href="/page"></a><p>Normal content</p>', '1 anchor'],
        'a picture as a link, without alt text' => ['<a href="/page"><img src="/logo.png"></a>', '1 image'],
    ]);

    it('names the language when only the other language has the fault', function (): void {
        $workspace = Workspace::factory()->create();
        $page = plannedPageWithText($workspace, '<a href="/page">Go to page</a>');
        plannedPageInGerman($workspace, $page, '<a href="/page"></a>');

        expect((new AccessibilityCheck)->run($workspace)->messages)->toHaveCount(1)
            ->and((new AccessibilityCheck)->run($workspace)->messages[0])->toContain('Spring programme (German)');
    });

    it('returns a clean result for accessible HTML', function (): void {
        $workspace = Workspace::factory()->create();
        plannedPageWithText($workspace, '<a href="/page">Go to page</a><a href="/img"><img src="/logo.png" alt="Our logo"></a>');

        $result = (new AccessibilityCheck)->run($workspace);

        expect($result->isClean())->toBeTrue()
            ->and($result->severity)->toBe(PublishCheckSeverity::Info);
    });
});
