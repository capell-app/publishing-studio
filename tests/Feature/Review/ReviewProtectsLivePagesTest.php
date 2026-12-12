<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Review\StagedPageReview;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

it("never saves a contributor's changes onto a page visitors see, from the header, Cmd+S or a forged call", function (array $dates): void {
    $page = pageVisitorsSee($dates);
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $translation = liveTranslation($page);
    $name = $page->name;
    $title = $translation->title;

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionVisible('saveDraft')
        ->assertActionVisible('submitPageForReview');

    $component = $editor->instance();
    throw_unless($component instanceof EditPage, RuntimeException::class);

    expect($component->getAction('submitPageForReview')?->getColor())->toBe('primary')
        ->and($component->getAction('saveDraft')?->getKeyBindings())->toBe(['mod+s']);

    $editor->fillForm(['name' => 'Unreviewed name'])
        ->set(translationTitlePath($translation), 'Unreviewed title')
        ->call('save')
        ->assertNotified(__('capell-admin::message.page_changes_need_review'))
        ->call('saveFormOnly');

    expect($page->refresh()->name)->toBe($name)
        ->and($translation->refresh()->title)->toBe($title)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->count())->toBe(1);
})->with([
    'live' => [[]],
    'scheduled' => [['visible_from' => now()->addWeek()]],
    'expired' => [['visible_from' => now()->subMonth(), 'visible_until' => now()->subDay()]],
]);

it("submits a contributor's changes, translation included, as a staged copy and leaves the live page and its translation alone", function (): void {
    $page = pageVisitorsSee();
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $translation = liveTranslation($page);
    $name = $page->name;
    $title = $translation->title;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Reviewed name'])
        ->set(translationTitlePath($translation), 'Reviewed title')
        ->callAction('submitPageForReview')
        ->assertHasNoFormErrors()
        ->assertRedirect(PageResource::getUrl('edit', ['record' => stagedCopyOf($page)]));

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
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $translation = liveTranslation($page);
    $urls = liveUrlsOf($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Reviewed name'])
        ->set(translationTitlePath($translation), 'Reviewed title')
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
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    $translation = liveTranslation($page);
    $title = $translation->title;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set(translationTitlePath($translation), 'First staged title')
        ->callAction('saveDraft')
        ->assertNotified(__('capell-publishing-studio::review.notifications.staged'))
        ->assertRedirect(PageResource::getUrl('edit', ['record' => stagedCopyOf($page)]));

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

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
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
        ->assertActionVisible('save')
        ->assertActionHidden('saveDraft')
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
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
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
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('saveDraft');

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

it("reviews a page on its single-page copy only, and leaves another workspace's claim on a live address alone", function (): void {
    $page = pageVisitorsSee();
    $other = Workspace::factory()->create(['kind' => WorkspaceKindEnum::Manual, 'status' => WorkspaceStatusEnum::InReview]);
    $liveUrl = PageUrl::query()->withoutGlobalScopes()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();
    DB::table($liveUrl->getTable())->where('id', $liveUrl->getKey())->update(['shadowed_by_workspace_id' => $other->id]);
    $wider = $page->replicate();
    $wider->forceFill(['uuid' => $page->uuid, 'workspace_id' => $other->id, 'shadowed_by_workspace_id' => 0])->saveQuietly();

    expect(StagedPageReview::copyInReview($page))->toBeNull();

    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveDraft')
        ->assertNotified(__('capell-publishing-studio::review.notifications.already_staged'));

    expect(DB::table($liveUrl->getTable())->where('id', $liveUrl->getKey())->value('shadowed_by_workspace_id'))->toBe($other->id)
        ->and(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->whereNotIn('workspace_id', [0, $other->id])->exists())->toBeFalse();
});

it('lets a contributor stage a page again once its earlier staged copy is discarded or its review deleted', function (string $ending): void {
    $page = pageVisitorsSee();
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('saveDraft');

    $first = stagedCopyOf($page);
    $workspace = Workspace::query()->findOrFail($first->workspace_id);

    if ($ending === 'discarded') {
        DeletePageDraftAction::run($first);
    } else {
        $workspace->delete();
    }

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveDraft')
        ->assertNotified(__('capell-publishing-studio::review.notifications.staged'));

    expect(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->whereNotIn('workspace_id', [0, $workspace->id])->count())->toBe(1);
})->with(['discarded', 'deleted']);

it('does not let a mark left by an ended workspace block staging a page', function (): void {
    $page = pageVisitorsSee();
    $ended = Workspace::factory()->create(['kind' => WorkspaceKindEnum::SinglePageDraft, 'status' => WorkspaceStatusEnum::Abandoned]);
    $translation = liveTranslation($page);
    DB::table($translation->getTable())->where('id', $translation->id)->update(['shadowed_by_workspace_id' => $ended->id]);
    signInForReview(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, $page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveDraft')
        ->assertNotified(__('capell-publishing-studio::review.notifications.staged'));

    expect(stagedCopyOf($page)->workspace_id)->not->toBe($ended->id);
});
