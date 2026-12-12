<?php

declare(strict_types=1);

use Capell\Admin\Livewire\Header\AdminTools;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Livewire\WorkspaceSwitcher;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Support\DomParser;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('workspace');

function workspaceToolsRows(): DOMXPath
{
    $html = Livewire::test(AdminTools::class)->assertSuccessful()->html();

    return new DOMXPath(DomParser::new($html)->getDocument());
}

function workspaceRowCount(DOMXPath $xpath, string $query): int
{
    $nodes = $xpath->query($query);
    assert($nodes instanceof DOMNodeList);

    return $nodes->length;
}

beforeEach(function (): void {
    Session::forget(ResolveWorkspaceContext::SESSION_KEY);
});

it('lists Published site and the open workspaces as rows of the admin header Tools menu', function (): void {
    Permission::findOrCreate('ViewAny:Workspace');
    Permission::findOrCreate('View:Workspace');
    test()->actingAs(test()->createUserWithPermission(['ViewAny:Workspace', 'View:Workspace']));

    $open = Workspace::factory()->create(['name' => 'Spring launch', 'status' => WorkspaceStatusEnum::Open->value]);
    Workspace::factory()->create(['name' => 'Old draft', 'status' => WorkspaceStatusEnum::Published->value]);

    $xpath = workspaceToolsRows();
    $menu = '//*[@data-capell-header-menu]//*[@data-capell-publishing-studio-workspaces]';

    expect(workspaceRowCount($xpath, $menu . '//button[@data-capell-published-site-row][@aria-current="true"]'))->toBe(1)
        ->and(workspaceRowCount($xpath, $menu . '//button[@data-capell-workspace-row="' . $open->id . '"][contains(@*[name()="x-on:click"], "capell-publishing-studio-switch-workspace")]'))->toBe(1)
        // Only open, in-review and approved workspaces are offered.
        ->and(workspaceRowCount($xpath, $menu . '//button[@data-capell-workspace-row]'))->toBe(1);

    // The header no longer carries a switcher of its own; the component that switches sits at the end of the page.
    Filament::setCurrentPanel('admin');
    expect(FilamentView::renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE)->toHtml())->not->toContain('capell-header-workspace-switcher')
        ->and(FilamentView::renderHook(PanelsRenderHook::BODY_END)->toHtml())->toContain('wire:name="capell-publishing-studio::workspace-switcher"');
});

it('marks the current workspace and offers the way back to the published site', function (): void {
    Permission::findOrCreate('ViewAny:Workspace');
    Permission::findOrCreate('View:Workspace');
    test()->actingAs(test()->createUserWithPermission(['ViewAny:Workspace', 'View:Workspace']));

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open->value]);
    Session::put(ResolveWorkspaceContext::SESSION_KEY, $workspace->id);

    $xpath = workspaceToolsRows();

    expect(workspaceRowCount($xpath, '//button[@data-capell-workspace-row="' . $workspace->id . '"][@aria-current="true"]'))->toBe(1)
        ->and(workspaceRowCount($xpath, '//button[@data-capell-published-site-row][contains(@*[name()="x-on:click"], "capell-publishing-studio-return-to-live")]'))->toBe(1);
});

it('shows no workspace rows to a user who may not view workspaces', function (): void {
    test()->actingAsUser();
    Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open->value]);

    expect(workspaceRowCount(workspaceToolsRows(), '//*[@data-capell-publishing-studio-workspaces]'))->toBe(0);
});

it('switches workspace and returns to the published site from the Tools row events', function (): void {
    Permission::findOrCreate('View:Workspace');
    test()->actingAs(test()->createUserWithPermission('View:Workspace'));
    $workspace = Workspace::factory()->create();

    Livewire::test(WorkspaceSwitcher::class)
        ->dispatch('capell-publishing-studio-switch-workspace', workspaceId: $workspace->id);

    expect(Session::get(ResolveWorkspaceContext::SESSION_KEY))->toBe($workspace->id);

    Livewire::test(WorkspaceSwitcher::class)
        ->dispatch('capell-publishing-studio-return-to-live');

    expect(Session::get(ResolveWorkspaceContext::SESSION_KEY))->toBeNull();
});

it('refuses a switch event for a workspace the user may not view', function (): void {
    test()->actingAsUser();
    $workspace = Workspace::factory()->create();

    Livewire::test(WorkspaceSwitcher::class)
        ->dispatch('capell-publishing-studio-switch-workspace', workspaceId: $workspace->id)
        ->assertForbidden();

    expect(Session::get(ResolveWorkspaceContext::SESSION_KEY))->toBeNull();
});

it('puts Published site, the workspaces and Manage workspaces inside Tools on the rendered admin page', function (): void {
    test()->actingAsAdmin();
    $open = Workspace::factory()->create(['name' => 'Spring launch', 'status' => WorkspaceStatusEnum::Open->value]);

    $html = get('/admin')->assertOk()->getContent();
    assert(is_string($html));
    $xpath = new DOMXPath(DomParser::new($html)->getDocument());
    $tools = '//*[contains(concat(" ", normalize-space(@class), " "), " fi-topbar-end ")]//*[@data-capell-header-menu]//*[@data-capell-publishing-studio-workspaces]';

    expect(workspaceRowCount($xpath, $tools . '//*[@data-capell-published-site-row][contains(@class, "fi-dropdown-list-item")]'))->toBe(1)
        ->and(workspaceRowCount($xpath, $tools . '//*[@data-capell-workspace-row="' . $open->id . '"][contains(@class, "fi-dropdown-list-item")]'))->toBe(1)
        ->and(workspaceRowCount($xpath, $tools . '//a[@data-capell-manage-workspaces-row][contains(@class, "fi-dropdown-list-item")]'))->toBe(1)
        // Nowhere else in the header, and the switcher that acts on the rows is on the page once.
        ->and(workspaceRowCount($xpath, '//*[@data-capell-publishing-studio-workspaces][not(ancestor::*[@data-capell-header-menu])]'))->toBe(0)
        ->and(workspaceRowCount($xpath, '//*[@*[name()="wire:name"]="capell-publishing-studio::workspace-switcher"]'))->toBe(1);
});

it('mounts the workspace switcher only for a signed-in user on a Capell admin panel', function (): void {
    $bodyEnd = static fn (): string => FilamentView::renderHook(PanelsRenderHook::BODY_END)->toHtml();
    Filament::setCurrentPanel('admin');

    expect($bodyEnd())->not->toContain('capell-publishing-studio::workspace-switcher');

    test()->actingAsAdmin();
    Filament::setCurrentPanel(Panel::make()->id('other-panel'));

    try {
        expect($bodyEnd())->not->toContain('capell-publishing-studio::workspace-switcher');
    } finally {
        Filament::setCurrentPanel('admin');
    }

    expect($bodyEnd())->toContain('capell-publishing-studio::workspace-switcher');
});
