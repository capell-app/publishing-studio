<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\HtmlCache\Enums\HtmlCachePermission;
use Capell\HtmlCache\Jobs\ClearAuthorisedPageCacheJob;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\PublishingStudio\Filament\Widgets\PageAlertsFilamentWidget;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    Queue::fake();

    foreach (HtmlCachePermission::names() as $name) {
        Permission::findOrCreate($name, 'web');
    }
});

function pageAlertsAuthorizationPage(Site $site, string $url): Page
{
    $page = Page::factory()->site($site)->withTranslations()->create();
    PageUrl::withoutEvents(fn (): PageUrl => PageUrl::factory()->page($page)->site($site)->language($site->language)->state(['url' => $url])->create());

    return $page->fresh() ?? $page;
}

/**
 * @param  list<string>  $permissions
 */
function pageAlertsAuthorizationSiteUser(Site $site, array $permissions): User
{
    $user = User::factory()->create();
    $roleName = 'page-alerts-site-role-' . $site->id . '-' . count($permissions);

    PermissionTeamContext::run($site->id, function () use ($user, $site, $roleName, $permissions): void {
        Role::findOrCreate($roleName, 'web')->syncPermissions($permissions);
        $user->assignRoleForSite($site, $roleName);
    }, $user);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user->fresh() ?? $user;
}

function pageAlertsAuthorizationWidget(Page $page): PageAlertsFilamentWidget
{
    $widget = new class($page) extends PageAlertsFilamentWidget
    {
        public function __construct(Page $page)
        {
            $this->record = $page;
        }
    };
    $widget->mount();

    return $widget;
}

function pageAlertsAuthorizationRun(PageAlertsFilamentWidget $widget): void
{
    $action = $widget->clearCacheAction();
    $closure = $action->getActionFunction();
    throw_unless($closure instanceof Closure, RuntimeException::class, 'Expected a refresh callback.');
    $action->evaluate($closure);
}

it('hides and refuses refresh for visitors to an editor without the cache clear permission', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAlertsAuthorizationPage($site, '/editor-page');
    $this->actingAs(pageAlertsAuthorizationSiteUser($site, [HtmlCachePermission::ViewCachedModelUrls->value]));

    $widget = pageAlertsAuthorizationWidget($page);
    $action = $widget->clearCacheAction();

    expect($action->isVisible())->toBeFalse()
        ->and($action->isAuthorized())->toBeFalse();

    pageAlertsAuthorizationRun($widget);

    Queue::assertNotPushed(ClearAuthorisedPageCacheJob::class);
});

it('refuses refresh for a page with an address on a site the editor cannot clear', function (): void {
    $siteA = Site::factory()->withTranslations()->create();
    $siteB = Site::factory()->withTranslations()->create();
    $page = pageAlertsAuthorizationPage($siteA, '/shared-page');
    PageUrl::withoutEvents(fn (): PageUrl => PageUrl::factory()->page($page)->site($siteB)->language($siteB->language)->state(['url' => '/shared-page-b'])->create());
    $this->actingAs(pageAlertsAuthorizationSiteUser($siteA, [HtmlCachePermission::ClearCachedModelUrls->value]));

    pageAlertsAuthorizationRun(pageAlertsAuthorizationWidget($page->fresh() ?? $page));

    Queue::assertNotPushed(ClearAuthorisedPageCacheJob::class);
});

it('queues an attributed refresh for an editor who may clear the page site', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAlertsAuthorizationPage($site, '/allowed-page');
    $editor = pageAlertsAuthorizationSiteUser($site, [HtmlCachePermission::ClearCachedModelUrls->value]);
    $this->actingAs($editor);

    $widget = pageAlertsAuthorizationWidget($page);

    expect($widget->clearCacheAction()->isVisible())->toBeTrue();

    pageAlertsAuthorizationRun($widget);

    Queue::assertPushed(
        ClearAuthorisedPageCacheJob::class,
        fn (ClearAuthorisedPageCacheJob $job): bool => $job->actor->is($editor) && $job->record->is($page),
    );
});

it('refuses a browser-side change of the page the alerts widget acts on', function (): void {
    $this->actingAsAdmin();
    $own = Page::factory()->withTranslations()->create();
    $other = Page::factory()->withTranslations()->create();

    expect(fn () => Livewire::test(PageAlertsFilamentWidget::class, ['recordKey' => (int) $own->getKey()])
        ->set('recordKey', (int) $other->getKey()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('speaks of the stored copy only when visitors see something older than what is live', function (int $minutes, bool $mayClear, bool $isSaid): void {
    $site = Site::factory()->withTranslations()->create();
    $page = pageAlertsAuthorizationPage($site, '/stored-page');
    $this->actingAs(pageAlertsAuthorizationSiteUser($site, [($mayClear ? HtmlCachePermission::ClearCachedModelUrls : HtmlCachePermission::ViewCachedModelUrls)->value]));
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/stored-page', 'url_hash' => CachedModelUrl::hashUrl('https://example.test/stored-page'), 'path' => '/stored-page',
        'site_id' => $site->id, 'language_id' => $site->language_id, 'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->getKey(),
        'cached_at' => now()->addMinutes($minutes),
    ]);

    expect(pageAlertsAuthorizationWidget($page)->alerts()->has('cached'))->toBe($isSaid);
})->with([
    'stored after the last change' => [1, true, false],
    'older than the last change' => [-60, true, true],
    'older, but nothing they can do' => [-60, false, false],
]);
