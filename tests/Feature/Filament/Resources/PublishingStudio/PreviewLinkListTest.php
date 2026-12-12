<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\BuildPreviewLinkUrlAction;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\Pages\ManagePreviewLinks;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function publishingStudioPreviewLink(Workspace $workspace, CarbonImmutable $expiresAt): PreviewLink
{
    return PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subDay(),
        'expires_at' => $expiresAt,
    ]);
}

/**
 * A workspace whose only page sits on the given site.
 *
 * @param  array<string, mixed>  $attributes
 */
function publishingStudioPreviewWorkspaceOnSite(Site $site, array $attributes = []): Workspace
{
    $workspace = Workspace::factory()->create($attributes);
    Page::withoutEvents(fn (): Page => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));

    return $workspace;
}

/** An admin whose role applies to one site only. */
function publishingStudioPreviewSiteAdmin(Site $site): Authenticatable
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
    $this->actingAsAdmin();
});

it('hides expired preview links until the filter is switched off', function (): void {
    $workspace = Workspace::factory()->createOne();
    $active = publishingStudioPreviewLink($workspace, CarbonImmutable::now()->addHour());
    $expired = publishingStudioPreviewLink($workspace, CarbonImmutable::now()->subHour());

    Livewire::test(ManagePreviewLinks::class)
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$expired])
        ->filterTable('hide_expired', false)
        ->assertCanSeeTableRecords([$active, $expired]);
});

it('offers the preview address to copy for a usable link', function (): void {
    $link = publishingStudioPreviewLink(Workspace::factory()->createOne(), CarbonImmutable::now()->addHour());

    Livewire::test(ManagePreviewLinks::class)
        ->assertTableActionVisible('copy_link', $link)
        ->mountTableAction('copy_link', $link)
        ->assertTableActionDataSet(['url' => BuildPreviewLinkUrlAction::run($link)]);
});

it('revokes a link from its row and then offers neither copy nor revoke', function (): void {
    $link = publishingStudioPreviewLink(Workspace::factory()->createOne(), CarbonImmutable::now()->addHour());

    Livewire::test(ManagePreviewLinks::class)
        ->callTableAction('revoke', $link)
        ->assertTableActionHidden('revoke', $link)
        ->assertTableActionHidden('copy_link', $link);

    expect($link->refresh()->revoked_at)->not->toBeNull();
});

it('shows preview links as sub-navigation beside workspaces', function (): void {
    Livewire::test(ManagePreviewLinks::class)
        ->assertSuccessful()
        ->assertSeeHtml('fi-page-sub-navigation')
        ->assertSeeHtml(WorkspaceResource::getUrl('index'));
});

it('keeps another site\'s preview links out of a site-limited editor\'s list and out of reach of revoke', function (): void {
    $north = Site::factory()->create();
    $south = Site::factory()->create();
    $own = publishingStudioPreviewLink(publishingStudioPreviewWorkspaceOnSite($north), CarbonImmutable::now()->addHour());
    $foreign = publishingStudioPreviewLink(publishingStudioPreviewWorkspaceOnSite($south), CarbonImmutable::now()->addHour());

    $this->actingAs(publishingStudioPreviewSiteAdmin($north));

    $list = Livewire::test(ManagePreviewLinks::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$foreign]);

    try {
        $list->callTableAction('revoke', $foreign);
    } catch (Throwable) {
        // A record outside the table's query cannot be resolved, so the action never runs.
    }

    expect($foreign->refresh()->revoked_at)->toBeNull();
});
