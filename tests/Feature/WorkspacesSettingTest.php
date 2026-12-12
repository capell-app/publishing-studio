<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Support\DomParser;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    WorkspaceContext::clear();
});

afterEach(function (): void {
    WorkspaceContext::clear();
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function workspacesSettingLivePage(): Page
{
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);

    return Page::factory()->site($site)->layout($layout)->withTranslations($language)->create([
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);
}

function workspacesSettingContributor(?Site $site): User
{
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $user;
}

function workspacesSettingAdminPage(): DOMXPath
{
    $html = get('/admin')->assertOk()->getContent();
    assert(is_string($html));

    return new DOMXPath(DomParser::new($html)->getDocument());
}

function workspacesSettingCount(DOMXPath $xpath, string $query): int
{
    $nodes = $xpath->query($query);
    assert($nodes instanceof DOMNodeList);

    return $nodes->length;
}

/**
 * Runs the settings migration as an upgrade or a fresh install does, twice to show it is idempotent,
 * and returns the value it stored.
 */
function workspacesSettingMigrate(): bool
{
    resolve(SettingsMigrator::class)->delete('publishing_studio.workspaces_enabled');

    /** @var SettingsMigration $migration */
    $migration = require dirname(__DIR__, 2) . '/database/settings/2026_12_10_120000_add_publishing_studio_workspaces_enabled_setting.php';
    $migration->up();
    $migration->up();

    app()->forgetInstance(PublishingStudioSettings::class);
    $settings = resolve(PublishingStudioSettings::class);
    $settings->refresh();

    return $settings->workspaces_enabled;
}

it('adds the setting switched off on a site that never used workspaces or reviews', function (): void {
    InstallPageReviewRolesAction::run();
    // Only the super admin holds a role; the installed review roles are unassigned.
    test()->actingAsAdmin();

    expect(workspacesSettingMigrate())->toBeFalse()
        ->and(PublishingStudioSettings::workspacesEnabled())->toBeFalse();
});

it('keeps workspaces on when upgrading a site that has a workspace', function (): void {
    Workspace::factory()->create();

    expect(workspacesSettingMigrate())->toBeTrue();
});

it('keeps workspaces on when upgrading a site with a page waiting in review', function (): void {
    $page = workspacesSettingLivePage();
    DB::table(TableName::resolve('page_workflow_states'))->insert([
        'page_uuid' => $page->uuid,
        'status' => 'in_review',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(workspacesSettingMigrate())->toBeTrue();
});

it('keeps workspaces on when upgrading a site where someone holds a review role', function (string $role): void {
    InstallPageReviewRolesAction::run();
    $site = workspacesSettingLivePage()->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, $role);

    expect(workspacesSettingMigrate())->toBeTrue();
})->with([InstallPageReviewRolesAction::ROLE_REVIEWER, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR]);

function workspacesSettingPagePermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return Permission::findOrCreate(FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'Page',
        case: $permissions->case,
    ))->name;
}

it('keeps workspaces on when upgrading a site where someone holds a role that edits pages without publishing them', function (): void {
    $site = workspacesSettingLivePage()->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    Role::findOrCreate('writer')->givePermissionTo([workspacesSettingPagePermission('view'), workspacesSettingPagePermission('update')]);

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, 'writer');

    expect(workspacesSettingMigrate())->toBeTrue();
});

it('leaves workspaces off when the only page editors held can also publish', function (): void {
    $site = workspacesSettingLivePage()->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    Role::findOrCreate('publisher')->givePermissionTo([
        workspacesSettingPagePermission('update'),
        Permission::findOrCreate(CapellPermission::PublishPage->name())->name,
    ]);

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, 'publisher');

    expect(workspacesSettingMigrate())->toBeFalse();
});

it('keeps workspaces on when upgrading a site where someone was given a review permission directly', function (): void {
    $site = workspacesSettingLivePage()->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    /** @var User $user */
    $user = test()->createUser();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    $user->givePermissionTo(Permission::findOrCreate(PublishingStudioPermission::ApproveWorkspace->value));

    expect(workspacesSettingMigrate())->toBeTrue();
});

it('treats workspaces as on while the setting has not been migrated, keeping the review gate', function (): void {
    resolve(SettingsMigrator::class)->delete('publishing_studio.workspaces_enabled');
    app()->forgetInstance(PublishingStudioSettings::class);

    expect(PublishingStudioSettings::workspacesEnabled())->toBeTrue()
        ->and(PageReviewGuard::handler())->not->toBeNull();
});

it('shows no workspace rows or switcher in the admin until workspaces are turned on', function (bool $enabled): void {
    $this->setWorkspacesEnabled($enabled);
    test()->actingAsAdmin();
    $workspace = Workspace::factory()->create(['name' => 'Spring launch', 'status' => WorkspaceStatusEnum::Open->value]);

    $xpath = workspacesSettingAdminPage();
    $expected = $enabled ? 1 : 0;

    expect(workspacesSettingCount($xpath, '//*[@data-capell-header-menu]//*[@data-capell-published-site-row]'))->toBe($expected)
        ->and(workspacesSettingCount($xpath, '//*[@data-capell-workspace-row="' . $workspace->id . '"]'))->toBe($expected)
        ->and(workspacesSettingCount($xpath, '//*[@*[name()="wire:name"]="capell-publishing-studio::workspace-switcher"]'))->toBe($expected);
})->with([
    'off' => [false],
    'on' => [true],
]);

it('refuses the review queue and workspace screens until workspaces are turned on', function (bool $enabled): void {
    $this->setWorkspacesEnabled($enabled);
    test()->actingAsAdmin();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $status = $enabled ? 200 : 403;

    get(PageReviewQueuePage::getUrl())->assertStatus($status);
    get(WorkspaceResource::getUrl('index'))->assertStatus($status);
})->with([
    'off' => [false],
    'on' => [true],
]);

it('saves a contributor change straight to the page and offers no review while workspaces are off', function (): void {
    $this->setWorkspacesEnabled(false);
    $page = workspacesSettingLivePage();
    workspacesSettingContributor($page->site);

    expect(PageReviewGuard::handler())->toBeNull();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertActionDoesNotExist('submitPageForReview')
        ->assertActionDoesNotExist('approvePageReview')
        ->assertActionVisible('save')
        ->fillForm(['name' => 'Saved straight away'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Saved straight away')
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->count())->toBe(1);
});

it('sends a contributor change to review once workspaces are on', function (): void {
    $this->setWorkspacesEnabled(true);
    $page = workspacesSettingLivePage();
    workspacesSettingContributor($page->site);

    expect(PageReviewGuard::handler())->not->toBeNull();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertActionVisible('submitPageForReview')
        ->assertActionHidden('save');
});
