<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Each rendered tile as label => [count, link], as a person sees it.
 *
 * @return array<string, array{value: string, url: string}>
 */
function publishingStudioWorkspaceTiles(): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => WorkspaceResource::class])->html();

    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        $tiles[html_entity_decode($match[2])] = ['value' => html_entity_decode($match[3]), 'url' => html_entity_decode($href[1] ?? '')];
    }

    return $tiles;
}

/**
 * A workspace whose only page sits on the given site.
 *
 * @param  array<string, mixed>  $attributes
 */
function publishingStudioWorkspaceOnSite(Site $site, array $attributes = []): Workspace
{
    $workspace = Workspace::factory()->create($attributes);
    Page::withoutEvents(fn (): Page => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));

    return $workspace;
}

/** An admin whose role applies to one site only. */
function publishingStudioSiteLimitedAdmin(Site $site): Authenticatable
{
    Role::findOrCreate('administrator', 'web');
    $admin = test()->createUserWithRole('administrator');
    throw_unless($admin instanceof User, RuntimeException::class, 'Expected the Capell test user.');
    foreach (['ViewAny:Workspace', 'View:Workspace'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    DB::table('model_has_roles')
        ->where('model_type', $admin->getMorphClass())
        ->where('model_id', $admin->id)
        ->update(['team_id' => $site->id]);
    $admin->unsetRelation('roles');

    return $admin;
}

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    $this->actingAsAdmin();
});

it('shows a filtering tile per active status above the workspaces list instead of tabs', function (): void {
    $page = Livewire::test(ManagePublishingStudio::class)
        ->assertSuccessful();

    expect(capell_test_instance($page->instance(), ManagePublishingStudio::class)->getTabs())->toBe([])
        ->and(array_keys(publishingStudioWorkspaceTiles()))->toContain('Open');
});

it('counts the workspaces in each status on its tile', function (): void {
    Workspace::factory()->open()->count(2)->create();
    Workspace::factory()->inReview()->createOne();
    Workspace::factory()->open()->createOne()->delete();

    $tiles = publishingStudioWorkspaceTiles();

    expect(array_map(static fn (array $tile): string => $tile['value'], $tiles))->toBe([
        'Open' => '2',
        'In review' => '1',
        'Approved' => '0',
        'Scheduled' => '0',
    ]);
});

it('lists only the workspaces a tile counted when its link is followed', function (): void {
    $review = Workspace::factory()->inReview()->createOne();
    $open = Workspace::factory()->open()->createOne();

    parse_str((string) parse_url(publishingStudioWorkspaceTiles()['In review']['url'], PHP_URL_QUERY), $query);

    expect($query)->toBe(['filters' => ['status' => ['value' => 'in_review']]]);

    Livewire::withQueryParams($query)
        ->test(ManagePublishingStudio::class)
        ->assertCanSeeTableRecords([$review])
        ->assertCanNotSeeTableRecords([$open]);
});

it('counts only the workspaces on an editor\'s own sites, even after an admin filled the cache', function (): void {
    $north = Site::factory()->create();
    $south = Site::factory()->create();
    publishingStudioWorkspaceOnSite($north, ['status' => WorkspaceStatusEnum::Open]);
    publishingStudioWorkspaceOnSite($south, ['status' => WorkspaceStatusEnum::Open]);
    publishingStudioWorkspaceOnSite($south, ['status' => WorkspaceStatusEnum::Open]);

    expect(publishingStudioWorkspaceTiles()['Open']['value'])->toBe('3');

    $this->actingAs(publishingStudioSiteLimitedAdmin($north));

    expect(publishingStudioWorkspaceTiles()['Open']['value'])->toBe('1');
});
