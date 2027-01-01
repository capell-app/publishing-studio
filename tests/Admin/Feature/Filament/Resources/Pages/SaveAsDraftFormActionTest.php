<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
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
    config(['permission.teams' => false]);
});

/** Signs in somebody who may edit and publish pages of this page's site, with these workspace rights and no others. */
function signInAsPageEditor(Page $page, string ...$workspaceRights): void
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $permissions = ['View:Page', 'Update:Page', 'Publish:Page', ...$workspaceRights];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $role = Role::findOrCreate('pages-only', 'web');
    $role->syncPermissions($permissions);

    $site = $page->site()->sole();
    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, $role);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($editor);
}

it('does not offer Save to a workspace to somebody who may not work in one, and says so when it is called', function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Live name', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    Workspace::factory()->create();
    signInAsPageEditor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('saveAsDraft')
        ->set('data.name', 'Typed name')
        ->call('mountAction', 'saveAsDraft')
        ->assertSuccessful()
        ->assertNotified(__('capell-publishing-studio::workspace.not_saved_to_workspace'))
        ->assertActionNotMounted()
        ->assertSet('data.name', 'Typed name');

    expect(Workspace::query()->count())->toBe(1)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->pluck('name')->all())->toBe(['Live name']);
});

it('asks for the right again when the window is sent, and keeps what was typed', function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Live name', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    signInAsPageEditor($page, 'Create:Workspace', 'Update:Workspace');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveAsDraft')
        ->set('data.name', 'Typed name')
        ->mountAction('saveAsDraft');

    Role::findByName('pages-only', 'web')->syncPermissions(['View:Page', 'Update:Page', 'Publish:Page']);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    auth()->user()?->unsetRelation('roles')->unsetRelation('permissions');

    $editor->call('callMountedAction')
        ->assertSuccessful()
        ->assertNotified(__('capell-publishing-studio::workspace.not_saved_to_workspace'))
        ->assertActionNotMounted()
        ->assertSet('data.name', 'Typed name');

    expect(Workspace::query()->count())->toBe(0);
});

it('is hidden from somebody who may start a workspace but not save into it', function (): void {
    $page = Page::factory()->withTranslations()->create();
    signInAsPageEditor($page, 'Create:Workspace');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertActionHidden('saveAsDraft');
});

it('saves to a new workspace for somebody with the workspace rights', function (): void {
    $page = Page::factory()->withTranslations()->create();
    signInAsPageEditor($page, 'Create:Workspace', 'Update:Workspace');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: ['location' => 'new'])
        ->assertHasNoActionErrors();

    expect(Workspace::query()->count())->toBe(1);
});

it('is not there for anybody while workspaces are off', function (): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $page = Page::factory()->withTranslations()->create();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertActionDoesNotExist('saveAsDraft');
});

it('is hidden when viewing a draft page', function (): void {
    $live = Page::factory()->withTranslations()->create();
    $workspace = Workspace::factory()->create();
    $draft = (new CopyOnWriteAction)->cloneForEdit(
        $live->fresh()->fill(['name' => 'draft name']),
        $workspace,
    );

    WorkspaceContext::set($workspace);

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertActionHidden('saveAsDraft');
});

it('creates a new SinglePageDraft workspace when selecting new', function (): void {
    $page = Page::factory()->withTranslations()->create();

    $before = Workspace::query()->where('kind', WorkspaceKindEnum::SinglePageDraft)->count();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: ['location' => 'new'])
        ->assertHasNoActionErrors();

    expect(Workspace::query()->where('kind', WorkspaceKindEnum::SinglePageDraft)->count())
        ->toBe($before + 1);
});

it('resolves to the selected existing workspace when selecting other', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $target = Workspace::factory()->create(['name' => 'Sprint 2']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: [
            'location' => 'other',
            'workspace_id' => $target->id,
        ])
        ->assertHasNoActionErrors()
        ->assertDispatched('workspace-changed', workspaceId: $target->id);
});

it("puts what was typed on the workspace's copy and leaves the page and its words as stored", function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Live name']);
    $target = Workspace::factory()->create();
    $words = Translation::query()->withoutGlobalScopes()->where('translatable_type', $page->getMorphClass())->sole();
    $stored = static fn (): array => Arr::except(
        Translation::query()->withoutGlobalScopes()->whereKey($words->getKey())->sole()->getAttributes(),
        ['shadowed_by_workspace_id'],
    );
    $before = $stored();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Draft name')
        ->set('data.translations.record-' . $words->id . '.title', 'Draft title')
        ->callAction('saveAsDraft', data: ['location' => 'other', 'workspace_id' => $target->id])
        ->assertHasNoActionErrors();

    expect($stored())->toBe($before)
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->value('name'))->toBe('Live name')
        ->and(Page::query()->withoutGlobalScopes()->where('workspace_id', $target->id)->sole()->name)->toBe('Draft name')
        ->and(Translation::query()->withoutGlobalScopes()->where('workspace_id', $target->id)->pluck('title')->all())->toBe(['Draft title']);
});

it('shows the saved-as-draft notification with the workspace name', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $target = Workspace::factory()->create(['name' => 'Sprint 2']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: [
            'location' => 'other',
            'workspace_id' => $target->id,
        ])
        ->assertNotified('Saved as draft in Sprint 2.');
});

it('offers staging a live page in a workspace behind the arrow, never as the main button', function (): void {
    $live = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $editor = Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])
        ->assertActionVisible('saveAsDraft')
        ->assertActionHasLabel('saveAsDraft', __('capell-publishing-studio::workspace.save_to_workspace'));

    $component = $editor->instance();
    throw_unless($component instanceof EditPage, RuntimeException::class);

    $topLevel = collect($component->getCachedHeaderActions())
        ->reject(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->map(fn (Action $action): ?string => $action->getName())
        ->all();
    $menu = collect($component->getCachedHeaderActions())
        ->filter(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))
        ->all();

    expect($topLevel)->not->toContain('saveAsDraft')
        ->and($menu)->toContain('saveAsDraft');
});

it('offers Save to a workspace behind the arrow on every page that is not a workspace copy', function (array $dates): void {
    $page = Page::factory()->withTranslations()->create($dates);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveAsDraft')
        ->assertActionHasLabel('saveAsDraft', __('capell-publishing-studio::workspace.save_to_workspace'));

    $component = $editor->instance();
    throw_unless($component instanceof EditPage, RuntimeException::class);

    $topLevel = collect($component->getCachedHeaderActions())
        ->reject(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->map(fn (Action $action): ?string => $action->getName())
        ->all();

    expect($topLevel)->not->toContain('saveAsDraft')
        ->and($component->getAction('saveAsDraft')?->getKeyBindings())->toBeNull();
})->with([
    'draft' => [fn (): array => ['visible_from' => now()->addCentury(), 'visible_until' => null]],
    'live' => [fn (): array => ['visible_from' => now()->subDay(), 'visible_until' => null]],
    'scheduled' => [fn (): array => ['visible_from' => now()->addWeek(), 'visible_until' => null]],
    'expired' => [fn (): array => ['visible_from' => now()->subMonth(), 'visible_until' => now()->subDay()]],
]);

it('saves an unpublished page in place from Save draft, without a dialog or a workspace', function (): void {
    expect(app()->bound('capell.workspace.page-draft-handler'))->toBeTrue();

    $visibleFrom = now()->addCentury()->startOfSecond();
    $page = Page::factory()->withTranslations()->create(['visible_from' => $visibleFrom, 'visible_until' => null]);
    $workspaces = Workspace::query()->count();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->assertActionHasLabel('saveDraft', __('capell-admin::page_saving.save_draft'))
        ->fillForm(['name' => 'Saved in place with Publishing Studio'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect($page->name)->toBe('Saved in place with Publishing Studio')
        ->and($page->workspace_id)->toBe(0)
        ->and($page->visible_from?->toDateTimeString())->toBe($visibleFrom->toDateTimeString())
        ->and(Workspace::query()->count())->toBe($workspaces)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->count())->toBe(1);
});

it('offers a page that waits in a workspace that one alone, and nothing while it cannot be saved there', function (): void {
    // Bug caught: a new workspace was offered, and refused at the last step.
    $page = Page::factory()->withTranslations()->create();
    $holder = Workspace::factory()->create(['name' => 'Spring menu']);
    Workspace::factory()->create(['name' => 'Summer menu']);
    (new CopyOnWriteAction)->cloneForEdit($page, $holder);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('saveAsDraft')
        ->assertMountedActionModalSee('Spring menu')
        ->assertMountedActionModalDontSee('Summer menu')
        ->assertMountedActionModalDontSee(__('capell-admin::message.save_as_draft_option_new'));

    $holder->update(['status' => WorkspaceStatusEnum::InReview]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertActionHidden('saveAsDraft');
});

it('saves to the same workspace again from the same form', function (): void {
    // Bug caught: the copy there counted as another page with this address, so only the first save went through.
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $spring = Workspace::factory()->create();
    $words = Translation::query()->withoutGlobalScopes()->where('translatable_type', $page->getMorphClass())->sole();
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Spring hours')
        ->callAction('saveAsDraft', data: $toSpring)
        ->set('data.translations.record-' . $words->id . '.title', 'Open until eight')
        ->callAction('saveAsDraft', data: $toSpring)
        ->assertHasNoErrors();

    expect(Page::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->name)->toBe('Spring hours')
        ->and(Translation::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->title)->toBe('Open until eight')
        ->and($page->refresh()->name)->toBe('Opening hours');
});

it('never puts the live words over what the workspace already says about the page', function (): void {
    // Bug caught: the form of the live page was saved whole over the copy, and the change made there before was gone.
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $spring = Workspace::factory()->create();
    $words = Translation::query()->withoutGlobalScopes()->where('translatable_type', $page->getMorphClass())->sole();
    $field = 'data.translations.record-' . $words->id;
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Spring hours')->callAction('saveAsDraft', data: $toSpring);

    // Opened again, the form shows the live words.
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Opening hours')
        ->set($field . '.title', 'Open until nine')
        ->set($field . '.meta.slug', 'open-until-nine')
        ->callAction('saveAsDraft', data: $toSpring);

    expect(Page::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->name)->toBe('Spring hours')
        ->and($page->refresh()->name)->toBe('Opening hours');

    // What was typed is still in the form.
    $form->assertSet($field . '.title', 'Open until nine');
});

it('does not put the words of an older tab over what somebody changed in the workspace since', function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $spring = Workspace::factory()->create();
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];
    $tab = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Spring hours')->callAction('saveAsDraft', data: $toSpring);
    $copy = Page::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole();

    Translation::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->forceFill(['title' => 'Written by a colleague'])->saveQuietly();
    $tab->set('data.name', 'Summer hours')->callAction('saveAsDraft', data: $toSpring);

    expect(Translation::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->title)->toBe('Written by a colleague')
        ->and($copy->refresh()->name)->toBe('Spring hours');

    $tab->assertSet('data.name', 'Summer hours');
});

it('keeps a place in the page tree, or a language taken out, that only the workspace has', function (string $change): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $parent = Page::factory()->site($page->site)->withTranslations()->create(['name' => 'About us']);
    $spring = Workspace::factory()->create();
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];
    $copy = new CopyOnWriteAction()->cloneForEdit($page, $spring);
    $words = new CopyOnWriteAction()->cloneForEdit(Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->sole(), $spring);

    $change === 'moved'
        ? $copy->forceFill(['parent_id' => $parent->id])->saveQuietly()
        : Translation::query()->withoutGlobalScopes()->whereKey($words->id)->toBase()->update(['deleted_at' => now()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Summer hours')->callAction('saveAsDraft', data: $toSpring);

    $stored = Page::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole();
    expect($stored->name)->toBe('Opening hours')
        ->and($stored->parent_id)->toBe($change === 'moved' ? $parent->id : null)
        ->and(Translation::query()->withoutGlobalScopes()->whereKey($words->id)->value('deleted_at') !== null)->toBe($change === 'language taken out');
})->with(['moved', 'language taken out']);

it('saves from a form opened again where the workspace says the same as the live page', function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $spring = Workspace::factory()->create();
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];

    new CopyOnWriteAction()->cloneForEdit($page, $spring);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Spring hours')->callAction('saveAsDraft', data: $toSpring);

    expect(Page::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->sole()->name)->toBe('Spring hours');
});

it('never takes a picture out of the workspace that was added there', function (bool $hasLivePicture, bool $sameTab): void {
    // Bug caught: only words were compared, and after a save the form shows the live picture again. The next save then removed the new one.
    Storage::fake('public');
    $blueprint = Blueprint::factory()->page()->admin('configurator', LandingPageConfigurator::getKey())->create();
    $page = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'blueprint_id' => $blueprint->id, 'visible_from' => now()->subDay(), 'visible_until' => null]);

    if ($hasLivePicture) {
        $page->addMediaFromString(UploadedFile::fake()->image('front.jpg')->getContent())->usingName('front')->usingFileName('front.jpg')->toMediaCollection('image', 'public');
    }

    // Saved by the form before, as pages are, so the copy differs in its picture alone.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('save')->assertHasNoErrors();

    $spring = Workspace::factory()->create();
    $toSpring = ['location' => 'other', 'workspace_id' => $spring->id];
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.image', [])
        ->set('data.image.' . str()->uuid(), UploadedFile::fake()->image('spring.jpg'))
        ->callAction('saveAsDraft', data: $toSpring);

    if (! $sameTab) {
        $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    }

    $form->set('data.name', 'Summer hours')->callAction('saveAsDraft', data: $toSpring)->assertSet('data.name', 'Summer hours');

    expect(Media::query()->withoutGlobalScopes()->where('workspace_id', $spring->id)->whereNull('deleted_at')->pluck('name')->all())->toBe(['spring']);
})->with(['in place of a live one' => [true], 'the first one' => [false]])->with(['the same tab' => [true], 'the page opened again' => [false]]);
