<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Livewire\PageApprovalStatus;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('renders nothing for a live page', function (): void {
    $page = Page::factory()->create()->fresh();

    Livewire::test(PageApprovalStatus::class, ['record' => $page])
        ->assertDontSee('Waiting on review')
        ->assertDontSee('Changes requested');
});

it('tells the page editor to leave it out unless a review has something to report', function (): void {
    $live = Page::factory()->createOne();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->refresh()->fill(['name' => 'x']), $workspace);

    expect(PageApprovalStatus::showsForRecord($live->refresh()))->toBeFalse()
        ->and(PageApprovalStatus::showsForRecord($draft->refresh()))->toBeTrue();
});

it('renders nothing when workspace status is Open', function (): void {
    $live = Page::factory()->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'x']), $workspace);

    Livewire::test(PageApprovalStatus::class, ['record' => $draft->fresh()])
        ->assertDontSee('Waiting on review');
});

it('shows Waiting on review title when status is InReview', function (): void {
    $live = Page::factory()->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'x']), $workspace);

    Livewire::test(PageApprovalStatus::class, ['record' => $draft->fresh()])
        ->assertSee('Waiting on review');
});

it('shows Changes requested title when latest approval action is ChangesRequested', function (): void {
    $live = Page::factory()->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'x']), $workspace);

    WorkspaceApproval::factory()->create([
        'workspace_id' => $workspace->id,
        'action' => WorkspaceApprovalActionEnum::ChangesRequested,
    ]);

    Livewire::test(PageApprovalStatus::class, ['record' => $draft->fresh()])
        ->assertSee('Changes requested');
});

it('forbids tampered record keys outside the actor site scope', function (): void {
    Permission::findOrCreate('View:Workspace');

    $allowedSite = Site::factory()->create();
    $blockedSite = Site::factory()->create();
    $viewer = publishingStudioTestInstance(
        test()->createUserWithPermission('View:Workspace'),
        User::class,
    );
    Role::findOrCreate('publishing-studio-site-viewer');
    $viewer->assignRoleForSite($allowedSite, 'publishing-studio-site-viewer');

    // The live page already exists on the other site; the viewer may not put a page live there.
    $live = Page::factory()->create(['site_id' => $blockedSite->getKey()]);

    test()->actingAs($viewer);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'Blocked draft']), $workspace);

    Livewire::test(PageApprovalStatus::class, ['recordKey' => $draft->getKey()])
        ->assertForbidden();
});

it('renders the review status with the page editor instead of loading it after the page opens', function (): void {
    $live = Page::factory()->withTranslations()->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'x']), $workspace);

    WorkspaceContext::set($workspace->fresh());

    try {
        Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
            ->assertOk()
            ->assertSee('Waiting on review')
            ->assertDontSeeHtml('fi-loading-section');
    } finally {
        WorkspaceContext::clear();
    }
});

it('tells the page editor to leave the panel out when a page has nothing waiting on review', function (): void {
    $live = Page::factory()->create();
    $otherLive = Page::factory()->create();
    $open = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Open]);
    $inReview = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $openDraft = (new CopyOnWriteAction)->cloneForEdit($live->fresh()->fill(['name' => 'open']), $open);
    $reviewDraft = (new CopyOnWriteAction)->cloneForEdit($otherLive->fresh()->fill(['name' => 'review']), $inReview);

    expect(PageApprovalStatus::showsForRecord($live->fresh()))->toBeFalse()
        ->and(PageApprovalStatus::showsForRecord($openDraft->refresh()))->toBeFalse()
        ->and(PageApprovalStatus::showsForRecord($reviewDraft->refresh()))->toBeTrue();
});
