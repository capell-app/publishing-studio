<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Contracts\Dashboard\ContentHealthDataProvider;
use Capell\Admin\Contracts\Dashboard\RecentlyPublishedDataProvider;
use Capell\Admin\Contracts\Dashboard\SiteStatsDataProvider;
use Capell\Admin\Data\Dashboard\RecentlyPublishedItemData;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Support\Dashboard\DefaultSiteStatsDataProvider;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Dashboard\BuildWorkspaceActivityAction;
use Capell\PublishingStudio\Actions\Dashboard\BuildWorkspaceMergeHistoryAction;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceSiteStatsDataProvider;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/*
 * What the dashboard says about published pages, after they were published the way people do it. A publish takes a page
 * out of its workspace, so none of this can be asked of a page that a test puts in a published workspace by hand.
 */

afterEach(function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId(null);
    $registrar->teams = false;
    $registrar->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** @param array<string, mixed> $attributes */
function livePageForFigures(string $name, array $attributes = [], string $description = 'When we are open.', ?string $slug = null): Page
{
    $page = Page::factory()->create(['name' => $name, 'visible_from' => now()->subYear(), 'updated_at' => now(), ...$attributes]);
    Translation::factory()->translatable($page)
        ->language(Language::query()->first() ?? Language::factory()->create())
        ->create(['title' => $name, 'meta' => ['description' => $description, 'slug' => $slug ?? Str::slug($name)]]);

    return $page;
}

function putInWorkspace(Page $page, string $name, ?Workspace $workspace = null): Workspace
{
    $workspace ??= Workspace::factory()->approved()->create();
    $page->name = $name;
    (new CopyOnWriteAction)->cloneForEdit($page, $workspace);

    return $workspace;
}

function publishFromWorkspace(Page $page, string $name): Workspace
{
    $workspace = putInWorkspace($page, $name);
    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    return $workspace;
}

/** @return list<string> */
function recentlyPublishedTitles(int $limit = 10): array
{
    return array_values(array_map(
        static fn (RecentlyPublishedItemData $item): string => $item->title,
        resolve(RecentlyPublishedDataProvider::class)->build($limit)->items->toCollection()->all(),
    ));
}

/** @return array<string, int> */
function contentHealthCounts(): array
{
    $counts = [];

    foreach (resolve(ContentHealthDataProvider::class)->build()->issues->toCollection() as $issue) {
        $counts[$issue->id] = $issue->count;
    }

    return $counts;
}

function editorOfSite(Site $site): User
{
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId($site->id);

    $role = Role::findOrCreate('figures-editor', 'web');

    foreach (['ViewAny:Page', 'View:Page', 'ViewAny:Workspace', 'View:Workspace'] as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, 'figures-editor');

    return $editor;
}

it('lists what was published last, from a workspace and in the editor, whether workspaces are on or off', function (bool $workspaces): void {
    $this->actingAsAdmin();
    livePageForFigures('About us');
    $hours = livePageForFigures('Opening hours');
    $contact = livePageForFigures('Contact');

    $this->travelTo(now()->subHour(), fn (): Workspace => publishFromWorkspace($hours, 'Winter hours'));
    PublishPageDraftAction::run($contact, $this->authenticatedUser(), null);
    $this->setWorkspacesEnabled($workspaces);

    expect(recentlyPublishedTitles())->toBe(['Contact', 'Winter hours', 'About us'])
        ->and(recentlyPublishedTitles(1))->toBe(['Contact'])
        ->and(RecentlyPublishedFilamentWidget::canView())->toBeTrue();

    Livewire::test(RecentlyPublishedFilamentWidget::class)->assertOk()->assertSeeInOrder(['Contact', 'Winter hours']);
})->with(['workspaces on' => true, 'workspaces off' => false]);

it('leaves out of the list what visitors do not see', function (): void {
    $this->actingAsAdmin();
    $hours = livePageForFigures('Opening hours');
    livePageForFigures('Next spring', ['visible_from' => now()->addMonth()]);
    livePageForFigures('Last summer', ['visible_until' => now()->subMonth()]);
    publishFromWorkspace(livePageForFigures('Closed shop'), 'Closed shop, now');
    Page::query()->where('name', 'Closed shop, now')->firstOrFail()->delete();
    putInWorkspace($hours, 'Hours still being written');

    expect(recentlyPublishedTitles())->toBe(['Opening hours']);
});

it('finds what can be better on the live pages, whether workspaces are on or off', function (bool $workspaces): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    publishFromWorkspace(livePageForFigures('Opening hours', ['site_id' => $site->id], description: ''), 'Winter hours');
    livePageForFigures('Contact', ['site_id' => $site->id, 'updated_at' => now()->subYear()]);
    livePageForFigures('Contact', ['site_id' => $site->id], slug: 'contact-us');
    livePageForFigures('Contact', ['site_id' => Site::factory()->create()->id]);
    putInWorkspace(livePageForFigures('Prices', ['site_id' => $site->id]), 'Prices, still being written');
    $this->setWorkspacesEnabled($workspaces);

    expect(contentHealthCounts())->toMatchArray(['missing_meta' => 1, 'duplicate_titles' => 2, 'stale' => 1]);
})->with(['workspaces on' => true, 'workspaces off' => false]);

it('does not call a page a double because its title is the same in two languages', function (): void {
    $this->actingAsAdmin();
    $page = livePageForFigures('Blog');
    Translation::factory()->translatable($page)->language(Language::factory()->create())->create(['title' => 'Blog']);

    expect(contentHealthCounts()['duplicate_titles'])->toBe(0);
});

it('says how many pages each workspace published', function (): void {
    $this->actingAsAdmin();
    $workspace = putInWorkspace(livePageForFigures('Opening hours'), 'Winter hours');
    putInWorkspace(livePageForFigures('Contact'), 'Contact us', $workspace);
    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    publishFromWorkspace(livePageForFigures('Prices'), 'New prices');

    expect(BuildWorkspaceMergeHistoryAction::run()->entries->toCollection()->pluck('pageCount', 'workspaceId')->get($workspace->id))->toBe(2)
        ->and(BuildWorkspaceActivityAction::run($this->authenticatedUser())->recentMerges->toCollection()->pluck('pageCount', 'workspaceId')->get($workspace->id))->toBe(2);
});

it('shows a publish in the merge history at once, also when somebody just looked', function (): void {
    $this->actingAsAdmin();
    $workspace = putInWorkspace(livePageForFigures('Opening hours'), 'Winter hours');
    expect((new WorkspaceMergeHistoryFilamentWidget)->data()->entries->toCollection()->pluck('workspaceId')->all())->toBe([]);

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect((new WorkspaceMergeHistoryFilamentWidget)->data()->entries->toCollection()->pluck('workspaceId')->all())->toBe([$workspace->id]);
});

it('counts the pages that wait in workspaces, whether one is chosen or not', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create();
    $waiting = putInWorkspace(livePageForFigures('Opening hours', ['site_id' => $site->id]), 'Winter hours');
    putInWorkspace(livePageForFigures('Contact'), 'Contact us', $waiting);
    publishFromWorkspace(livePageForFigures('Prices'), 'New prices');
    $stats = resolve(WorkspaceSiteStatsDataProvider::class);

    expect(resolve(SiteStatsDataProvider::class)->build('last_30_days')->workQueueCount)->toBe(2)
        ->and($stats->buildFor('last_30_days', $site->id)->workQueueCount)->toBe(1)
        ->and($stats->build('last_30_days')->publishedCount)->toBe(1);

    WorkspaceContext::set($waiting);
    expect($stats->build('last_30_days')->workQueueCount)->toBe(2);
});

it('leaves the figures to Core while workspaces are off', function (): void {
    $this->setWorkspacesEnabled(false);

    expect(resolve(SiteStatsDataProvider::class)::class)->toBe(DefaultSiteStatsDataProvider::class);
});

it('names no page of a type that is limited to a role the person does not have', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    $limited = Blueprint::factory()->page()->createOne();
    $limited->roleRestrictions()->create(['role_id' => Role::findOrCreate('board', 'web')->getKey()]);
    livePageForFigures('Opening hours', ['site_id' => $site->id]);
    livePageForFigures('Board minutes', ['site_id' => $site->id, 'blueprint_id' => $limited->id]);

    expect(recentlyPublishedTitles())->toContain('Opening hours', 'Board minutes');

    $this->actingAs(editorOfSite($site));

    expect(recentlyPublishedTitles())->toBe(['Opening hours']);
});

it('tells an editor of one site nothing about another', function (): void {
    $this->actingAsAdmin();
    [$own, $other] = Site::factory()->count(2)->create()->all();
    $ownPublish = publishFromWorkspace(livePageForFigures('Opening hours', ['site_id' => $own->id], description: ''), 'Winter hours');
    publishFromWorkspace(livePageForFigures('Secret merger', ['site_id' => $other->id], description: ''), 'Secret merger, signed');
    $both = putInWorkspace(livePageForFigures('Contact', ['site_id' => $own->id]), 'Contact us');
    putInWorkspace(livePageForFigures('Secret prices', ['site_id' => $other->id]), 'Secret prices, new', $both);
    (new Publisher)->publish($both, bypassWindow: true, bypassChecks: true);
    putInWorkspace(livePageForFigures('Jobs', ['site_id' => $own->id]), 'Jobs, new');
    putInWorkspace(livePageForFigures('Secret jobs', ['site_id' => $other->id]), 'Secret jobs, new');

    $editor = editorOfSite($own);
    $this->actingAs($editor);
    $stats = resolve(SiteStatsDataProvider::class)->build('last_30_days');

    expect(implode(' ', recentlyPublishedTitles()))->toContain('Winter hours')->not->toContain('Secret')
        ->and(contentHealthCounts()['missing_meta'])->toBe(1)
        ->and($stats->workQueueCount)->toBe(1)
        ->and($stats->publishedCount)->toBe(2)
        ->and(BuildWorkspaceActivityAction::run($editor)->recentMerges->toCollection()->pluck('workspaceId')->all())->toBe([$ownPublish->id]);

    auth()->logout();
    expect(recentlyPublishedTitles())->toBe([])->and(contentHealthCounts()['missing_meta'])->toBe(0);
});
