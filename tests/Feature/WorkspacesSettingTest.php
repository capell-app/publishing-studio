<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;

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
    $settings = resolve(SettingsMigrator::class);

    if ($settings->exists('publishing_studio.workspaces_enabled')) {
        $settings->delete('publishing_studio.workspaces_enabled');
    }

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

/** The run of migrations that brings the package's first settings, on a site that has them or not. */
function workspacesSettingFirstRun(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/settings/2026_05_10_190867_01_add_publishing_studio_settings.php';
    assert($migration instanceof SettingsMigration);
    event(new MigrationStarted($migration, 'up', '2026_05_10_190867_01_add_publishing_studio_settings'));
}

it('keeps workspaces on for a role that edits pages without publishing them when upgrading, and not on a first install', function (string $case): void {
    // Nothing ran since the package was installed, so its first settings are in the last run the site knows of.
    DB::table('migrations')->where('migration', '2026_05_10_190867_01_add_publishing_studio_settings')->delete();
    DB::table('migrations')->insert(['migration' => '2026_05_10_190867_01_add_publishing_studio_settings', 'batch' => 99]);
    $page = workspacesSettingLivePage();
    // Core keeps this for every page, also on a site without the package.
    DB::table(TableName::resolve('page_workflow_states'))->insert(['page_uuid' => $page->uuid, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

    if ($case !== 'an update that lost its list of migrations') {
        DB::table('settings')->where('group', 'publishing_studio')->delete();
    }

    if ($case !== 'an update') {
        workspacesSettingFirstRun();
    }

    if ($case === 'an update after the install in one process') {
        event(new MigrationsEnded('up'));
    }

    $site = $page->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    Role::findOrCreate('writer')->givePermissionTo([workspacesSettingPagePermission('view'), workspacesSettingPagePermission('update')]);

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, 'writer');

    expect(workspacesSettingMigrate())->toBe($case !== 'a first install');
    event(new MigrationsEnded('up'));
})->with(['a first install', 'an update', 'an update after the install in one process', 'an update that lost its list of migrations']);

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

it('names neither workspaces nor approvals in the admin while both are off', function (bool $enabled): void {
    $this->setWorkspacesEnabled($enabled);
    test()->actingAsAdmin();

    $xpath = workspacesSettingAdminPage();
    $links = workspacesSettingCount($xpath, '//a[contains(@href, "workspace") or contains(@href, "publishing-studio") or contains(@href, "page-review")]');
    $named = [];
    // The groups of tools in the admin of Core are called workspaces too.
    $ofCore = __('capell-admin::workspace.switcher_tools.open');

    foreach ($xpath->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::template)]') ?: [] as $text) {
        if (trim((string) $text->nodeValue) !== $ofCore && preg_match('/workspace|approval|for review/i', (string) $text->nodeValue) === 1) {
            $named[] = trim((string) $text->nodeValue);
        }
    }

    expect($links > 0)->toBe($enabled)
        ->and($enabled ? [] : $named)->toBe([]);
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

it('keeps an unfinished workspace within reach while workspaces are off, for whoever has the right', function (): void {
    $this->setWorkspacesEnabled(false);
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open->value]);
    test()->actingAsAdmin();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    get(WorkspaceResource::getUrl('index'))->assertOk();
    expect(WorkspaceResource::shouldRegisterNavigation())->toBeFalse();

    $workspace->update(['status' => WorkspaceStatusEnum::Published->value]);
    get(WorkspaceResource::getUrl('index'))->assertForbidden();
});

it('holds the changes to a live page in its draft, also while a copy of it waits in a workspace', function (): void {
    $page = workspacesSettingLivePage();

    expect(PageReviewGuard::canStage($page))->toBeFalse();

    $workspace = Workspace::factory()->create(['kind' => WorkspaceKindEnum::SinglePageDraft, 'status' => WorkspaceStatusEnum::Open]);
    (new CopyOnWriteAction)->cloneForEdit($page, $workspace);
    $this->setWorkspacesEnabled(false);
    $copy = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', $workspace->id)->sole();

    expect(PageReviewGuard::canStage($page))->toBeFalse()
        ->and(PageReviewGuard::canStage($copy))->toBeTrue();
});
