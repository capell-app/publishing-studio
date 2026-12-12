<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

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

it('defaults location to active when a workspace context is set', function (): void {
    $active = Workspace::factory()->create();
    $page = Page::factory()->withTranslations()->create();

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    WorkspaceContext::set($active);

    $component
        ->mountAction('saveAsDraft')
        ->assertSchemaStateSet(['location' => 'active']);
});

it('offers staging a live page in a workspace under More, never as a Save draft button', function (): void {
    $live = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $editor = Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])
        ->assertActionVisible('saveAsDraft')
        ->assertActionHasLabel('saveAsDraft', __('capell-publishing-studio::workspace.save_to_workspace'))
        ->assertActionHidden('saveDraft');

    $component = $editor->instance();
    throw_unless($component instanceof EditPage, RuntimeException::class);

    $topLevel = collect($component->getCachedHeaderActions())
        ->reject(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->map(fn (Action $action): ?string => $action->getName())
        ->all();
    $more = collect($component->getCachedHeaderActions())
        ->filter(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))
        ->all();

    expect($topLevel)->not->toContain('saveAsDraft')
        ->and($more)->toContain('saveAsDraft');
});

it('offers Save to a workspace under More on every page that is not a workspace copy', function (array $dates): void {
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
        ->assertActionHasLabel('saveDraft', __('capell-admin::button.save_version'))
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
