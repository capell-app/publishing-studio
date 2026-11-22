<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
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

it('shows a contributor Submit for review but neither Approve nor Publish, and the submit lands the page in review', function (): void {
    $site = reviewSite();
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, [$site]);
    $page = reviewablePage($site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertActionVisible('submitPageForReview')
        ->assertActionHidden('approvePageReview')
        ->assertActionHidden('requestPageReviewChanges')
        ->callAction('submitPageForReview')
        ->assertNotified();

    expect(pageReviewStatus($page))->toBe(PageWorkflowStatus::InReview->value);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('submitPageForReview');
});

it('lets a reviewer approve a submitted page from the queue and keeps Core as the gate for a contributor', function (): void {
    $site = reviewSite();
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_CONTRIBUTOR, [$site]);
    $page = reviewablePage($site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('submitPageForReview');

    expect(PageReviewQueuePage::canAccess())->toBeFalse();

    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$site]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('approvePageReview')
        ->assertActionHidden('submitPageForReview');

    Livewire::test(PageReviewQueuePage::class)
        ->assertCanSeeTableRecords([$page])
        ->callTableAction('approvePageReview', $page)
        ->assertNotified();

    expect(pageReviewStatus($page))->toBe(PageWorkflowStatus::Approved->value);
});

it('sends a page back with the reviewer note', function (): void {
    $site = reviewSite();
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$site]);
    $page = reviewablePage($site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('submitPageForReview');

    Livewire::test(PageReviewQueuePage::class)
        ->callTableAction('requestPageReviewChanges', $page, data: ['note' => 'Shorten the intro.'])
        ->assertNotified();

    $state = PageWorkflowState::query()->where('page_uuid', $page->uuid)->sole();

    expect($state->status)->toBe(PageWorkflowStatus::ChangesRequested)
        ->and($state->requested_changes_note)->toBe('Shorten the intro.');
});

it('lists only in-review pages on the reviewer sites', function (): void {
    $mine = reviewSite();
    $other = reviewSite();
    actingAsPageReviewRole(InstallPageReviewRolesAction::ROLE_REVIEWER, [$mine]);

    $inReview = reviewablePage($mine);
    $draft = reviewablePage($mine);
    $foreign = reviewablePage($other);

    foreach ([$inReview, $foreign] as $page) {
        PageWorkflowState::query()->create([
            'page_uuid' => $page->uuid,
            'status' => PageWorkflowStatus::InReview,
            'submitted_at' => now(),
        ]);
    }

    Livewire::test(PageReviewQueuePage::class)
        ->assertCanSeeTableRecords([$inReview])
        ->assertCanNotSeeTableRecords([$draft, $foreign]);
});

it('seeds only permissions that code enforces: no publish for the contributor, publish and the queue for the reviewer', function (): void {
    InstallPageReviewRolesAction::run();
    InstallPageReviewRolesAction::run();

    $contributor = Role::query()->where('name', InstallPageReviewRolesAction::ROLE_CONTRIBUTOR)->sole()->permissions->pluck('name')->all();
    $reviewer = Role::query()->where('name', InstallPageReviewRolesAction::ROLE_REVIEWER)->sole()->permissions->pluck('name')->all();

    expect($contributor)->toEqualCanonicalizing(['ViewAny:Page', 'View:Page', 'Update:Page'])
        ->and($reviewer)->toEqualCanonicalizing(['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'View:PageReviewQueuePage']);
});
