<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Widgets\PageAlertsFilamentWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/**
 * @param  list<Site>  $sites
 */
function actingAsPageReviewRole(string $role, array $sites): void
{
    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var User $user */
    $user = test()->createUser();

    foreach ($sites as $site) {
        $user->assignRoleForSite($site, $role);
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($sites[0]->id);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
}

function reviewablePage(Site $site): Page
{
    $language = $site->language ?? Language::factory()->create();
    $layout = Layout::query()->where('site_id', $site->getKey())->first() ?? Layout::factory()->site($site)->default()->create(['containers' => []]);

    return Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
}

/** A copy in a workspace, as reviews were made before approvals worked on the page's draft. */
function reviewCopy(Page $page): Page
{
    $author = auth()->user();
    throw_unless($author instanceof User, RuntimeException::class);
    $workspace = CreatePageDraftWorkspaceAction::make()->build($page, $author, requiredApprovalLevels: 1);
    $workspace->save();
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    throw_unless($copy instanceof Page, RuntimeException::class);
    AnchorStagedPageContentAction::run($page, $copy, $workspace);

    return $copy;
}

function reviewSite(): Site
{
    $language = Language::factory()->create();

    return Site::factory()->withTranslations($language)->language($language)->create();
}

function pageReviewStatus(Page $page): ?string
{
    $status = PageWorkflowState::query()->where('page_uuid', $page->uuid)->first()?->status;

    return $status?->value;
}

it('lets a reviewer approve a submitted live page on the copy holding its changes and keeps Core as the gate for a contributor', function (): void {
    $site = reviewSite();
    $page = reviewablePage($site);
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, [$site]);
    $copy = reviewCopy($page);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertActionHidden('approvePageReview')
        ->assertActionHidden('requestPageReviewChanges')
        ->callAction('submitPageForReview')
        ->assertNotified();

    expect(PageReviewQueuePage::canAccess())->toBeFalse();

    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$site]);

    // The page visitors see shows none of the changes, so it is not where they are approved.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('approvePageReview')
        ->assertActionHidden('submitPageForReview');

    Livewire::test(PageReviewQueuePage::class)
        ->assertCanSeeTableRecords([$page])
        ->assertTableActionHidden('approvePageReview', $page);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertActionHidden('submitPageForReview')
        ->callAction('approvePageReview')
        ->assertNotified();

    expect(pageReviewStatus($page))->toBe(PageWorkflowStatus::Approved->value);
});

it('finds the address of a copy, and names a missing one only when there is none', function (bool $hasAddress): void {
    $site = reviewSite();
    $page = reviewablePage($site);
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$site]);
    $copy = reviewCopy($page);

    if (! $hasAddress) {
        PageUrl::query()->withoutGlobalScopes()->where('workspace_id', $copy->workspace_id)->delete();
    }

    $widget = Livewire::test(PageAlertsFilamentWidget::class, ['record' => $copy]);
    $says = str_contains($widget->html(), e(__('capell-admin::message.page_no_urls')));

    expect($says)->toBe(! $hasAddress);
})->with(['with one' => true, 'without' => false]);

it('sends a page back with the reviewer note', function (): void {
    $site = reviewSite();
    $page = reviewablePage($site);
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$site]);

    $copy = reviewCopy($page);
    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])->callAction('submitPageForReview');

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->callAction('requestPageReviewChanges', data: ['note' => 'Shorten the intro.'])
        ->assertNotified();

    $state = PageWorkflowState::query()->where('page_uuid', $page->uuid)->sole();

    expect($state->status)->toBe(PageWorkflowStatus::ChangesRequested)
        ->and($state->requested_changes_note)->toBe('Shorten the intro.');
});

it('lists only in-review pages on the reviewer sites', function (): void {
    $mine = reviewSite();
    $other = reviewSite();
    $inReview = reviewablePage($mine);
    $draft = reviewablePage($mine);
    $foreign = reviewablePage($other);
    // Sent as approvals work now: it waits on the dashboard, not on the list of copies.
    $withoutCopy = reviewablePage($mine);
    PageWorkflowState::query()->create(['page_uuid' => $withoutCopy->uuid, 'status' => PageWorkflowStatus::InReview, 'submitted_at' => now()]);

    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$mine]);

    foreach ([$inReview, $foreign] as $page) {
        Workspace::query()->whereKey(reviewCopy($page)->workspace_id)->update(['status' => WorkspaceStatusEnum::InReview->value]);
        PageWorkflowState::query()->create([
            'page_uuid' => $page->uuid,
            'status' => PageWorkflowStatus::InReview,
            'submitted_at' => now(),
        ]);
    }

    Livewire::test(PageReviewQueuePage::class)
        ->assertCanSeeTableRecords([$inReview])
        ->assertCanNotSeeTableRecords([$draft, $foreign, $withoutCopy]);
});

it('seeds only permissions that code enforces: no publish for the contributor, publish and the queue for the reviewer', function (): void {
    InstallPageReviewRolesAction::run();
    InstallPageReviewRolesAction::run();

    $contributor = Role::query()->where('name', InstallPageReviewRolesAction::ROLE_CONTRIBUTOR)->sole()->permissions->pluck('name')->all();
    $reviewer = Role::query()->where('name', InstallPageReviewRolesAction::ROLE_REVIEWER)->sole()->permissions->pluck('name')->all();

    expect($contributor)->toEqualCanonicalizing(['ViewAny:Page', 'View:Page', 'Update:Page'])
        ->and($reviewer)->toEqualCanonicalizing(['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'View:PageReviewQueuePage']);
});
