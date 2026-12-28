<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\TypedWords;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    WorkspaceContext::clear();
    // A cache warmed before the test schema existed would switch the workspace
    // scope off and let staged copies load from anywhere, as they never do live.
    WorkspaceContextScope::flushWorkspaceColumnCache();
});

afterEach(function (): void {
    WorkspaceContext::clear();
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function signInForReview(string $role, ?Site $site, ?User $user = null): User
{
    throw_unless($site instanceof Site, RuntimeException::class, 'The page needs a site.');

    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! $user instanceof User) {
        /** @var User $user */
        $user = test()->createUser();
        $user->assignRoleForSite($site, $role);
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $user;
}

/**
 * @param  array<string, mixed>  $dates
 */
function pageVisitorsSee(array $dates = []): Page
{
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);

    return Page::factory()->site($site)->layout($layout)->withTranslations($language)->create([
        'visible_from' => now()->subDay(),
        'visible_until' => null,
        ...$dates,
    ]);
}

function liveTranslation(Page $page): Translation
{
    return Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', $page->getKey())
        ->where('workspace_id', 0)
        ->sole();
}

function stagedCopyOf(Page $page): Page
{
    return Page::query()->withoutGlobalScopes()
        ->where('uuid', $page->uuid)
        ->where('workspace_id', '>', 0)
        ->sole();
}

function stagedTranslationOf(Page $page): Translation
{
    $copy = stagedCopyOf($page);

    return Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $copy->getMorphClass())
        ->where('translatable_id', $copy->getKey())
        ->where('workspace_id', $copy->workspace_id)
        ->whereNull('deleted_at')
        ->sole();
}

/** The page's own copy in a workspace, as reviews were made before approvals worked on the page's draft. */
function copyMadeForReview(Page $page, User $author): Page
{
    $workspace = CreatePageDraftWorkspaceAction::make()->build($page, $author, requiredApprovalLevels: 1);
    $workspace->save();
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    throw_unless($copy instanceof Page, RuntimeException::class, 'The page has no copy.');
    AnchorStagedPageContentAction::run($page, $copy, $workspace);

    return $copy;
}

/**
 * @return array<int, string>
 */
function liveUrlsOf(Page $page): array
{
    return PageUrl::query()->withoutGlobalScopes()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->where('workspace_id', 0)
        ->whereNull('deleted_at')
        ->orderBy('url')
        ->get()
        ->map(static fn (PageUrl $url): string => $url->url)
        ->values()
        ->all();
}

function translationTitlePath(Translation $translation): string
{
    return sprintf('data.translations.record-%d.title', $translation->id);
}

it("never saves a contributor's changes onto a page visitors see, also by a forged call and while a copy of it waits", function (array $dates, bool $hasCopy): void {
    $page = pageVisitorsSee($dates);
    $author = signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $copy = $hasCopy ? copyMadeForReview($page, $author) : null;
    $translation = liveTranslation($page);
    $name = $page->name;
    $title = $translation->title;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('submitPageForReview')
        ->fillForm(['name' => 'Unreviewed name'])
        ->set(translationTitlePath($translation), 'Unreviewed title')
        ->call('save')
        ->call('saveFormOnly');

    expect($page->refresh()->name)->toBe($name)
        ->and($translation->refresh()->title)->toBe($title)
        ->and($copy?->refresh()->name)->toBe($hasCopy ? $name : null)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->count())->toBe($hasCopy ? 2 : 1);
})->with([
    'live' => [[]],
    'scheduled' => [['visible_from' => now()->addWeek()]],
])->with(['without a copy' => false, 'with a copy' => true]);

it("submits a contributor's changes, translation included, as a staged copy and leaves the live page and its translation alone", function (): void {
    $page = pageVisitorsSee();
    copyMadeForReview($page, signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site));
    $translation = liveTranslation($page);
    $name = $page->name;
    $title = $translation->title;

    Livewire::test(EditPage::class, ['record' => stagedCopyOf($page)->getRouteKey()])
        ->fillForm(['name' => 'Reviewed name'])
        ->set(translationTitlePath(stagedTranslationOf($page)), 'Reviewed title')
        ->callAction('submitPageForReview')
        ->assertHasNoFormErrors();

    $copy = stagedCopyOf($page);
    $workspace = Workspace::query()->findOrFail($copy->workspace_id);
    $stagedTranslation = Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $copy->getMorphClass())
        ->where('translatable_id', $copy->getKey())
        ->where('workspace_id', $workspace->id)
        ->sole();

    expect($page->refresh()->name)->toBe($name)
        ->and($translation->refresh()->title)->toBe($title)
        ->and($copy->name)->toBe('Reviewed name')
        ->and($stagedTranslation->title)->toBe('Reviewed title')
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(PageWorkflowState::query()->where('page_uuid', $page->uuid)->sole()->status)->toBe(PageWorkflowStatus::InReview);
});

it('lets a reviewer open, approve and publish the staged copy, which puts exactly those changes live', function (): void {
    $page = pageVisitorsSee();
    copyMadeForReview($page, signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site));
    $translation = liveTranslation($page);
    $urls = liveUrlsOf($page);

    Livewire::test(EditPage::class, ['record' => stagedCopyOf($page)->getRouteKey()])
        ->fillForm(['name' => 'Reviewed name'])
        ->set(translationTitlePath(stagedTranslationOf($page)), 'Reviewed title')
        ->callAction('submitPageForReview');

    $copy = stagedCopyOf($page);
    signInForReview(InstallPageReviewRolesAction::ROLE_REVIEWER, $page->site);

    // The queue opens the staged copy, not the page visitors see.
    Livewire::test(PageReviewQueuePage::class)
        ->assertCanSeeTableRecords([$page])
        ->assertTableActionHidden('approvePageReview', $page);

    $stagedTranslation = Translation::query()->withoutGlobalScopes()->where('translatable_id', $copy->getKey())->sole();

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertSet('data.name', 'Reviewed name')
        ->assertSet(translationTitlePath($stagedTranslation), 'Reviewed title')
        ->callAction('approvePageReview')
        ->assertNotified();

    expect(Workspace::query()->findOrFail($copy->workspace_id)->status)->toBe(WorkspaceStatusEnum::Approved);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->callAction('publish')
        ->assertHasNoActionErrors();

    $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $liveTranslations = Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $live->getMorphClass())
        ->where('translatable_id', $live->getKey())
        ->where('workspace_id', 0)
        ->whereNull('deleted_at')
        ->get();

    expect($live->name)->toBe('Reviewed name')
        ->and($liveTranslations)->toHaveCount(1)
        ->and($liveTranslations->sole()->title)->toBe('Reviewed title')
        ->and($liveTranslations->sole()->language_id)->toBe($translation->language_id)
        ->and($urls)->not->toBeEmpty()
        ->and(liveUrlsOf($live))->toBe($urls)
        ->and(Workspace::query()->findOrFail($copy->workspace_id)->status)->toBe(WorkspaceStatusEnum::Published);
});

it('lets a contributor keep editing what they staged, then freezes it once it is submitted', function (): void {
    $page = pageVisitorsSee();
    copyMadeForReview($page, signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site));
    $translation = liveTranslation($page);
    $title = $translation->title;

    Livewire::test(EditPage::class, ['record' => stagedCopyOf($page)->getRouteKey()])
        ->set(translationTitlePath(stagedTranslationOf($page)), 'First staged title')
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    $copy = stagedCopyOf($page);
    $workspace = Workspace::query()->findOrFail($copy->workspace_id);
    $staged = Translation::query()->withoutGlobalScopes()->where('translatable_id', $copy->getKey())->sole();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::Open)
        ->and($staged->title)->toBe('First staged title');

    // The address table writes outside the copy's workspace, so it stays read-only there.
    $addresses = new UrlsRelationManager;
    $addresses->ownerRecord = $copy;
    $addresses->pageClass = EditPage::class;

    expect($addresses->isReadOnly())->toBeTrue();

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertSet(translationTitlePath($staged), 'First staged title')
        ->assertActionVisible('saveDraft')
        ->set(translationTitlePath($staged), 'Second staged title')
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect(Translation::query()->withoutGlobalScopes()->where('translatable_id', $copy->getKey())->sole()->title)->toBe('Second staged title')
        ->and($translation->refresh()->title)->toBe($title);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->set(translationTitlePath($staged), 'Submitted title')
        ->callAction('submitPageForReview')
        ->assertHasNoFormErrors();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(Translation::query()->withoutGlobalScopes()->where('translatable_id', $copy->getKey())->sole()->title)->toBe('Submitted title');

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertActionHidden('saveDraft')
        ->set(translationTitlePath($staged), 'Changed after submitting')
        ->call('save')
        ->assertNotified(__('capell-admin::message.staged_page_locked'));

    expect(Translation::query()->withoutGlobalScopes()->where('translatable_id', $copy->getKey())->sole()->title)->toBe('Submitted title')
        ->and($translation->refresh()->title)->toBe($title);
});

it('reopens the staged copy for its author when the reviewer requests changes', function (): void {
    $page = pageVisitorsSee();
    $author = signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    copyMadeForReview($page, $author);

    Livewire::test(EditPage::class, ['record' => stagedCopyOf($page)->getRouteKey()])
        ->fillForm(['name' => 'Needs work'])
        ->callAction('submitPageForReview');

    $copy = stagedCopyOf($page);
    signInForReview(InstallPageReviewRolesAction::ROLE_REVIEWER, $page->site);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->callAction('requestPageReviewChanges', data: ['note' => 'Shorter, please.'])
        ->assertNotified();

    expect(Workspace::query()->findOrFail($copy->workspace_id)->status)->toBe(WorkspaceStatusEnum::Open);

    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site, $author);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->fillForm(['name' => 'Shorter'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($copy->refresh()->name)->toBe('Shorter')
        ->and($page->refresh()->name)->not->toBe('Shorter');
});

it('keeps saving a page visitors see for someone who can publish it', function (): void {
    $page = pageVisitorsSee();
    signInForReview(InstallPageReviewRolesAction::ROLE_REVIEWER, $page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHasLabel('save', __('capell-admin::page_saving.save'))
        ->fillForm(['name' => 'Published straight away'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Published straight away')
        ->and(Workspace::query()->count())->toBe(0);
});

it("opens a single-page review to the page's reviewer only while every staged row belongs to that page", function (string $kind): void {
    $page = pageVisitorsSee();
    // A live page on another site, whose rows are slipped into the review below.
    $other = pageVisitorsSee();
    copyMadeForReview($page, signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site));

    Livewire::test(EditPage::class, ['record' => stagedCopyOf($page)->getRouteKey()])
        ->fillForm(['name' => 'Reviewed name'])
        ->callAction('submitPageForReview');

    $workspace = Workspace::query()->findOrFail(stagedCopyOf($page)->workspace_id);
    $reviewer = signInForReview(InstallPageReviewRolesAction::ROLE_REVIEWER, $page->site);

    expect(Gate::forUser($reviewer)->allows('approve', $workspace))->toBeTrue();

    // A row of the page on another site, slipped into the same workspace.
    $foreign = $kind === 'translation'
        ? liveTranslation($other)
        : PageUrl::query()->withoutGlobalScopes()->where('pageable_id', $other->getKey())->where('pageable_type', $other->getMorphClass())->firstOrFail();
    DB::table($foreign->getTable())->where('id', $foreign->getKey())->update(['workspace_id' => $workspace->id]);

    expect(Gate::forUser($reviewer)->allows('view', $workspace))->toBeFalse()
        ->and(Gate::forUser($reviewer)->allows('approve', $workspace))->toBeFalse()
        ->and(Gate::forUser($reviewer)->allows('publish', $workspace))->toBeFalse();
})->with(['translation', 'web address']);

it('publishes a staged copy without a language removed from it, keeping a language added to the page while it was in review', function (): void {
    $page = pageVisitorsSee();
    $kept = liveTranslation($page);
    $removedLanguage = Language::factory()->create();
    Translation::factory()->translatable($page)->language($removedLanguage)->create(['title' => 'Removed in the copy']);
    copyMadeForReview($page, signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site));

    $copy = stagedCopyOf($page);
    $stagedRemoved = Translation::query()->withoutGlobalScopes()
        ->where('translatable_id', $copy->getKey())
        ->where('language_id', $removedLanguage->getKey())
        ->sole();

    $editor = Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()]);
    $translations = $editor->get('data.translations');
    throw_unless(is_array($translations), RuntimeException::class, 'The copy has no translations.');
    unset($translations['record-' . $stagedRemoved->id]);
    $editor->set('data.translations', $translations)->callAction('submitPageForReview');

    // Another editor adds a language to the page while its copy is in review.
    $addedLanguage = Language::factory()->create();
    Translation::factory()->translatable($page)->language($addedLanguage)->create(['title' => 'Added while in review']);

    signInForReview(InstallPageReviewRolesAction::ROLE_REVIEWER, $page->site);
    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])->callAction('approvePageReview');
    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])->callAction('publish')->assertHasNoActionErrors();

    $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $languages = Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $live->getMorphClass())
        ->where('translatable_id', $live->getKey())
        ->where('workspace_id', 0)
        ->whereNull('deleted_at')
        ->pluck('language_id')
        ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
        ->sort()
        ->values()
        ->all();

    expect($languages)->toBe(collect([$kept->language_id, $addedLanguage->getKey()])->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->sort()->values()->all());
});

it('publishes the pictures that were on the form its draft was made from', function (string $change): void {
    Storage::fake('public');
    $page = pageVisitorsSee();
    $page->update(['blueprint_id' => Blueprint::factory()->page()->admin('configurator', LandingPageConfigurator::getKey())->create()->id]);

    $picture = $page->addMediaFromString(UploadedFile::fake()->image('front.jpg')->getContent())->usingName('front')->usingFileName('front.jpg')->toMediaCollection('image', 'public');
    test()->actingAsAdmin();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    expect(array_keys((array) $editor->get('data.image')))->toBe([$picture->uuid]);

    if ($change !== 'kept') {
        $editor->set('data.image', []);
    }

    if ($change === 'replaced') {
        $editor->set('data.image', [UploadedFile::fake()->image('new.jpg')]);
    }

    $editor->callAction('saveAsDraft', ['location' => 'new'])->assertHasNoActionErrors();
    expect($page->fresh()?->media()->pluck('uuid')->all())->toBe([$picture->uuid]);

    $copy = stagedCopyOf($page);
    $workspace = Workspace::query()->sole();
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    $release = resolve(Publisher::class)->publish($workspace, bypassWindow: true, bypassChecks: true);
    $published = match ($change) {
        'removed' => [],
        'kept' => ['front'],
        default => ['new'],
    };

    expect($copy->fresh()?->getAttribute('workspace_id'))->toBe(0)
        ->and($copy->fresh()?->media()->pluck('name')->all())->toBe($published)
        ->and($picture->fresh())->not->toBeNull();

    // The page takes its own picture back, and only that.
    $this->travel(1)->minutes();
    new Rollback()->rollbackTo(Version::query()->orderBy('number')->firstOrFail());
    expect($page->fresh()?->media()->pluck('name')->all())->toBe(['front']);

    $this->travel(1)->minutes();
    new Rollback()->rollbackTo($release->refresh());
    expect($copy->fresh()?->media()->pluck('name')->all())->toBe($published);
})->with(['removed', 'kept', 'replaced']);

it("does not let a contributor save into or submit another editor's multi-page workspace", function (): void {
    $page = pageVisitorsSee();
    $workspace = Workspace::factory()->create(['kind' => WorkspaceKindEnum::Manual, 'status' => WorkspaceStatusEnum::Open]);
    WorkspaceContext::runWith($workspace, function () use ($page): void {
        Page::query()->whereKey($page->getKey())->firstOrFail()->update(['name' => 'Release name']);
    });
    WorkspaceContext::clear();
    $copy = stagedCopyOf($page);
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertActionHidden('saveDraft')
        ->fillForm(['name' => 'Contributor name'])
        ->call('saveFormOnly')
        ->callAction('submitPageForReview');

    expect($copy->refresh()->name)->toBe('Release name')
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Open);
});

it('refuses in words to save a page to a second workspace, keeps the changes and leaves no empty workspace', function (string $location): void {
    test()->actingAsAdmin();
    $page = pageVisitorsSee();
    $holder = Workspace::factory()->create(['name' => 'Spring menu', 'status' => WorkspaceStatusEnum::Open]);
    (new CopyOnWriteAction)->cloneForEdit($page, $holder);
    $other = Workspace::factory()->create(['name' => 'Summer menu', 'status' => WorkspaceStatusEnum::Open]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Typed for later')
        ->callAction('saveAsDraft', ['location' => $location, 'workspace_id' => $other->id])
        ->assertNotified(__('capell-publishing-studio::review.notifications.in_another_workspace'))
        ->assertSet('data.name', 'Typed for later');

    // What was typed is still there on coming back.
    TypedWords::restore(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]))->assertSet('data.name', 'Typed for later');

    expect(Workspace::query()->pluck('name')->all())->toEqualCanonicalizing(['Spring menu', 'Summer menu'])
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', $other->id)->exists())->toBeFalse()
        ->and($page->refresh()->name)->not->toBe('Typed for later');
})->with(['a new one' => 'new', 'another one' => 'other']);

it('saves a page to the workspace that already holds it', function (): void {
    test()->actingAsAdmin();
    $page = pageVisitorsSee();
    $holder = Workspace::factory()->create(['name' => 'Spring menu', 'status' => WorkspaceStatusEnum::Open]);
    (new CopyOnWriteAction)->cloneForEdit($page, $holder);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Kept in spring'])
        ->callAction('saveAsDraft', ['location' => 'other', 'workspace_id' => $holder->id])
        ->assertHasNoFormErrors();

    expect(stagedCopyOf($page)->name)->toBe('Kept in spring')
        ->and($page->refresh()->name)->not->toBe('Kept in spring');
});

it('leaves no empty workspace behind when the page has a mistake in it', function (): void {
    test()->actingAsAdmin();
    $page = pageVisitorsSee();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => ''])
        ->callAction('saveAsDraft', ['location' => 'new'])
        ->assertHasErrors(['data.name']);

    expect(Workspace::query()->count())->toBe(0)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->count())->toBe(1);
});

it('holds a picture added to a draft copy, and refuses to turn it live without the publish right', function (): void {
    Storage::fake('public');
    $page = pageVisitorsSee();
    $live = $page->addMediaFromString(UploadedFile::fake()->image('front.jpg')->getContent())->usingFileName('front.jpg')->toMediaCollection('image', 'public');
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $held = new Media;
    $held->forceFill([...Arr::except($live->getAttributes(), ['id', 'uuid']), 'uuid' => (string) str()->uuid(), 'workspace_id' => 7])->save();

    expect($held->update(['name' => 'Changed while held']))->toBeTrue()
        ->and(fn (): bool => $held->forceFill(['workspace_id' => 0])->save())->toThrow(AuthorizationException::class)
        ->and(fn (): bool => $live->fresh()?->forceFill(['workspace_id' => 7])->save() ?? true)->toThrow(AuthorizationException::class);
});
