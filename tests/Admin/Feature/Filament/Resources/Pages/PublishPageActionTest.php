<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin');
    $adminUser = $this->createUser();
    $adminUser->assignRole('super_admin');
    $this->actingAs($adminUser);

    WorkspaceContext::clear();
});

afterEach(function (): void {
    WorkspaceContext::clear();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function draftInWorkspace(WorkspaceStatusEnum $status): Page
{
    $live = Page::factory()->withTranslations()->create();
    $workspace = Workspace::factory()->create(['status' => $status->value]);

    $draft = (new CopyOnWriteAction)->cloneForEdit(
        $live->fresh()->fill(['name' => 'draft name']),
        $workspace,
    );

    throw_unless($draft instanceof Page, RuntimeException::class, 'Expected a page draft.');

    return $draft;
}

function draftWorkspace(Page $draft): Workspace
{
    $workspace = $draft->getAttribute('workspace');

    if (! $workspace instanceof Workspace) {
        throw new RuntimeException('Expected the draft workspace to be loaded.');
    }

    return $workspace;
}

it('is hidden on a live page', function (): void {
    $page = Page::factory()->withTranslations()->create();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('publish');
});

it('is visible on a draft with Open status', function (): void {
    $draft = draftInWorkspace(WorkspaceStatusEnum::Open);

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionVisible('publish');
});

it('is visible on a draft with Approved status', function (): void {
    $draft = draftInWorkspace(WorkspaceStatusEnum::Approved);

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionVisible('publish');
});

it('is hidden for users who can update the page but cannot publish the workspace', function (): void {
    Permission::findOrCreate('View:Page');
    Permission::findOrCreate('ViewAny:Page');
    Permission::findOrCreate('Update:Page');

    $draft = draftInWorkspace(WorkspaceStatusEnum::Approved);
    $site = Site::query()->findOrFail($draft->site_id);
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $roleName = 'page-workspace-editor';
    $role = Role::findOrCreate($roleName, 'web');
    $role->givePermissionTo(['View:Page', 'ViewAny:Page', 'Update:Page']);

    $user = $this->createUser();
    $user->assignRoleForSite($site, $roleName);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    $this->actingAs($user);

    expect($user->isGlobalAdmin())->toBeFalse()
        ->and($user->getAssignedSiteIds()->all())->toBe([$site->getKey()]);

    Gate::define('update', fn (mixed $actor, Page $record): bool => true);

    WorkspaceContext::set(draftWorkspace($draft));

    expect($user->can('update', $draft))->toBeTrue();

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionHidden('publish');
});

it('is disabled on a draft with InReview status', function (): void {
    $draft = draftInWorkspace(WorkspaceStatusEnum::InReview);

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionDisabled('publish');
});

it('publishes the workspace and returns user to live record', function (): void {
    $draft = draftInWorkspace(WorkspaceStatusEnum::Approved);
    $workspaceId = $draft->workspace_id;

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->callAction('publish')
        ->assertNotified();

    $workspace = Workspace::query()
        ->whereKey($workspaceId)
        ->first();

    expect($workspace?->status)->toBe(WorkspaceStatusEnum::Published);

    expect(
        Page::query()
            ->withoutGlobalScopes()
            ->where('id', $draft->getKey())
            ->where('workspace_id', 0)
            ->exists(),
    )->toBeTrue();
});

it('shows the Resubmit for review action when latest approval is ChangesRequested', function (): void {
    $draft = draftInWorkspace(WorkspaceStatusEnum::Open);

    WorkspaceApproval::factory()->create([
        'workspace_id' => $draft->workspace_id,
        'action' => WorkspaceApprovalActionEnum::ChangesRequested->value,
    ]);

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionVisible('resubmitForReview');
});

/**
 * A page draft made the way an editor makes one: Save draft on the live page,
 * into a new workspace, which then holds the draft row the tests open.
 */
function draftSavedFromEditor(WorkspaceStatusEnum $status): Page
{
    $live = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])
        ->callAction('saveAsDraft', data: ['location' => 'new'])
        ->assertHasNoActionErrors();

    $draft = Page::query()->withoutGlobalScopes()
        ->where('uuid', $live->uuid)
        ->where('workspace_id', '>', 0)
        ->sole();

    Workspace::query()->whereKey($draft->workspace_id)->update(['status' => $status->value]);

    return $draft;
}

it('never starts a second workspace from Save draft on a workspace draft', function (): void {
    $draft = draftSavedFromEditor(WorkspaceStatusEnum::Open);
    $workspaces = Workspace::query()->count();

    WorkspaceContext::set(draftWorkspace($draft));

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->assertActionHidden('save')
        ->callAction('saveDraft');

    expect(Workspace::query()->count())->toBe($workspaces)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $draft->uuid)->where('workspace_id', '>', 0)->count())->toBe(1);
});

it('offers Submit for review, never a Publish that says Published, to someone who can update the page but not publish the workspace', function (): void {
    Permission::findOrCreate('View:Page');
    Permission::findOrCreate('ViewAny:Page');
    Permission::findOrCreate('Update:Page');

    $draft = draftInWorkspace(WorkspaceStatusEnum::Open);
    $site = Site::query()->findOrFail($draft->site_id);
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::findOrCreate('page-workspace-editor', 'web');
    $role->givePermissionTo(['View:Page', 'ViewAny:Page', 'Update:Page']);

    $user = $this->createUser();
    $user->assignRoleForSite($site, 'page-workspace-editor');

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    $this->actingAs($user);

    Gate::define('update', fn (mixed $actor, Page $record): bool => true);

    WorkspaceContext::set(draftWorkspace($draft));

    $component = Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionHidden('publish')
        ->assertActionHidden('save')
        ->assertActionVisible('submitPageForReview');

    $editor = $component->instance();

    throw_unless($editor instanceof EditPage, RuntimeException::class, 'Expected the page editor.');

    expect($editor->getAction('submitPageForReview')?->getColor())->toBe('primary');
});

it('quotes the advice setup wrote before a draft that still shows it is published', function (): void {
    // Bug caught: Publish on a draft puts setup's advice to the owner in front of visitors without a word.
    $page = Page::factory()->withTranslations()->create();
    $advice = '<p>Give the best way to reach you first, whether that is a phone number or a form.</p>';
    $page->translations()->firstOrFail()->update(['content' => $advice]);
    $site = Site::query()->whereKey($page->site_id)->firstOrFail();
    $site->forceFill(['meta' => [...$site->meta ?? [], 'guided_setup' => [
        'page_uuids' => [$page->uuid],
        'spec' => ['pages' => [['slug' => 'contact', 'sections' => [['content' => $advice]]]]],
    ]]])->save();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: ['location' => 'new'])
        ->assertHasNoActionErrors();
    $draft = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', '>', 0)->firstOrFail();
    $workspace = Workspace::query()->whereKey($draft->getAttribute('workspace_id'))->firstOrFail();
    $otherPage = Page::factory()->withTranslations()->create(['site_id' => $page->site_id])->refresh();
    WorkspaceContext::set($workspace);

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->mountAction('publish')
        ->assertMountedActionModalSee('Give the best way to reach you first');

    // Every page of the workspace goes live with the one that is open, so the other one is named.
    $other = (new CopyOnWriteAction)->cloneForEdit($otherPage, $workspace);

    Livewire::test(EditPage::class, ['record' => $other->getRouteKey()])
        ->mountAction('publish')
        ->assertMountedActionModalSee('These pages still show advice on what to write: ' . $page->name);
});

/** An approved draft of one page, opened by someone with only a page review role on its site. */
function approvedPageDraftFor(string $role): Page
{
    $draft = draftInWorkspace(WorkspaceStatusEnum::Approved);
    draftWorkspace($draft)->update(['kind' => WorkspaceKindEnum::SinglePageDraft]);
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $user = User::factory()->createOne();
    $user->assignRoleForSite(Site::query()->findOrFail($draft->site_id), $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($draft->site_id);
    test()->actingAs($user);
    WorkspaceContext::set(draftWorkspace($draft));

    return $draft;
}

function changeLivePageName(Page $draft, string $name): void
{
    DB::table($draft->getTable())->where('uuid', $draft->uuid)->where('workspace_id', 0)->update(['name' => $name]);
}

function livePageName(Page $draft): mixed
{
    return DB::table($draft->getTable())->where('uuid', $draft->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->value('name');
}

it('lets a page reviewer, who cannot open Workspaces, choose to replace live changes on the page itself', function (): void {
    $draft = approvedPageDraftFor(InstallPageReviewRolesAction::ROLE_REVIEWER);
    changeLivePageName($draft, 'Corrected <b>name</b>');

    expect(WorkspaceResource::canAccess())->toBeFalse();

    $editor = Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->mountAction('publish')
        ->assertMountedActionModalSee('This was changed on the live site after this draft was started')
        ->assertMountedActionModalSee(__('capell-publishing-studio::workspace.live_edit_conflict.replace'))
        ->callMountedAction()
        ->assertHasActionErrors(['replace_live_changes']);

    expect(livePageName($draft))->toBe('Corrected <b>name</b>');

    $editor->setActionData(['replace_live_changes' => true])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::message.published_notification', ['page' => 'draft name']));

    expect(livePageName($draft))->toBe('draft name');
});

it('publishes nothing from the page when live changes again after the choice was shown', function (): void {
    $draft = approvedPageDraftFor(InstallPageReviewRolesAction::ROLE_REVIEWER);
    changeLivePageName($draft, 'First correction');

    $editor = Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])->mountAction('publish');
    changeLivePageName($draft, 'Second correction');
    $editor->setActionData(['replace_live_changes' => true])
        ->callMountedAction()
        ->assertNotified(__('capell-admin::workspace.notifications.publish_blocked'));

    expect(livePageName($draft))->toBe('Second correction');
});

it('refuses the choice on the server when the publish permission was taken away while the window was open', function (): void {
    $draft = approvedPageDraftFor(InstallPageReviewRolesAction::ROLE_REVIEWER);
    changeLivePageName($draft, 'Corrected name');
    $editor = Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])->mountAction('publish');

    auth()->user()?->syncRoles([InstallPageReviewRolesAction::ROLE_CONTRIBUTOR]);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    auth()->user()?->unsetRelation('roles')->unsetRelation('permissions');

    $editor->setActionData(['replace_live_changes' => true])->callMountedAction();

    expect(livePageName($draft))->toBe('Corrected name')
        ->and(draftWorkspace($draft)->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);
});
