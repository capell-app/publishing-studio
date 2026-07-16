<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Facades\CapellPublishingStudio;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Support\PublishingStudioManager;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    app()->forgetInstance(PublishingStudioManager::class);
    CapellPublishingStudio::clearResolvedInstance(PublishingStudioManager::class);

    Role::findOrCreate('super_admin');
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
    $adminUser = $this->createUser();
    $adminUser->assignRole('super_admin');
    $adminUser->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);
    $this->actingAs($adminUser);
});

it('runs the full live -> draft -> publish cycle', function (): void {
    $page = Page::factory()->withTranslations()->create(['name' => 'About ' . Str::random(12)]);

    // Step 1: save as draft (new workspace)
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveAsDraft', data: ['location' => 'new'])
        ->assertHasNoActionErrors();

    $draft = Page::query()->withoutGlobalScopes()
        ->where('uuid', $page->uuid)
        ->where('workspace_id', '>', 0)
        ->first();

    $draft = publishingStudioTestInstance($draft, Page::class);
    $workspace = Workspace::query()
        ->whereKey($draft->workspace_id)
        ->where('kind', WorkspaceKindEnum::SinglePageDraft)
        ->first();

    $workspace = publishingStudioTestInstance($workspace, Workspace::class);

    // The Publisher only accepts Approved/Scheduled. A freshly saved draft
    // starts in Open — approve it here so publish can proceed. In the real UI
    // this happens via the approval flow (see Task 5).
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    // Step 2: publish through the domain service. Filament action behaviour
    // is covered separately by PublishPageActionTest; this lifecycle test must
    // not depend on process-global Filament action registry state.
    $version = $workspace->runInContext(function () use ($workspace): Version {
        $actor = $this->authenticatedUser();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $actor->unsetRelation('permissions')->unsetRelation('roles');
        $freshWorkspace = publishingStudioTestInstance($workspace->fresh(), Workspace::class);

        expect($actor->can('publish', $freshWorkspace))->toBeTrue();

        return resolve(Publisher::class)->publish($freshWorkspace, $actor);
    });

    $version = publishingStudioTestInstance($version, Version::class);

    // Step 3: the page should now be live, the workspace published
    $freshWorkspace = publishingStudioTestInstance($workspace->fresh(), Workspace::class);

    expect(Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->exists())->toBeTrue()
        ->and($version->is_live)->toBeTrue()
        ->and($version->source_workspace_id)->toBe($workspace->getKey())
        ->and($freshWorkspace->status)->toBe(WorkspaceStatusEnum::Published);
});

it('publishes a page draft as a replacement with its stable uuid and changed data', function (): void {
    $actor = $this->authenticatedUser();
    $live = Page::factory()->withTranslations()->create(['name' => 'Original advisory page']);
    $liveId = publishingStudioPageDraftIntegerKey($live);
    $liveUuid = $live->uuid;

    $draft = SaveRecordDraftAction::run(
        $live,
        ['name' => 'Published advisory page'],
        $actor,
    );
    $draftPage = publishingStudioTestInstance($draft->record, Page::class);

    expect($draftPage->uuid)->toBe($liveUuid)
        ->and($draftPage->name)->toBe('Published advisory page');

    $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(
        publishingStudioTestInstance($draft->workspace->fresh(), Workspace::class),
        $actor,
        bypassWindow: true,
        bypassChecks: true,
    );

    $published = Page::query()
        ->where('uuid', $liveUuid)
        ->where('workspace_id', 0)
        ->firstOrFail();

    expect($published->name)->toBe('Published advisory page')
        ->and(publishingStudioPageDraftIntegerKey($published))->not->toBe($liveId)
        ->and(Page::query()->withoutGlobalScopes()->whereKey($liveId)->whereNull('deleted_at')->exists())->toBeFalse();
});

it('retargets page urls across repeated page publications', function (): void {
    $actor = $this->authenticatedUser();
    $original = Page::factory()->withTranslations()->create(['name' => 'Repeatable advisory page']);
    $original->load('pageUrls');
    $pageUrlIds = $original->pageUrls->modelKeys();
    $originalId = publishingStudioPageDraftIntegerKey($original);
    $pageUuid = $original->uuid;

    $firstDraft = SaveRecordDraftAction::run(
        $original,
        ['name' => 'First published advisory page'],
        $actor,
    );
    $firstDraft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(
        publishingStudioTestInstance($firstDraft->workspace->fresh(), Workspace::class),
        $actor,
        bypassWindow: true,
        bypassChecks: true,
    );
    $firstPublished = Page::query()
        ->where('uuid', $pageUuid)
        ->where('workspace_id', 0)
        ->firstOrFail();
    $firstPublishedId = publishingStudioPageDraftIntegerKey($firstPublished);

    expect(PageUrl::query()
        ->withoutGlobalScopes()
        ->whereIn('id', $pageUrlIds)
        ->pluck('pageable_id')
        ->unique()
        ->values()
        ->all())->toBe([$firstPublishedId]);

    $secondDraft = SaveRecordDraftAction::run(
        $firstPublished,
        ['name' => 'Second published advisory page'],
        $actor,
    );
    $secondDraft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(
        publishingStudioTestInstance($secondDraft->workspace->fresh(), Workspace::class),
        $actor,
        bypassWindow: true,
        bypassChecks: true,
    );
    $secondPublished = Page::query()
        ->where('uuid', $pageUuid)
        ->where('workspace_id', 0)
        ->firstOrFail();
    $secondPublishedId = publishingStudioPageDraftIntegerKey($secondPublished);

    expect($secondPublished->name)->toBe('Second published advisory page')
        ->and($secondPublishedId)->not->toBe($firstPublishedId)
        ->and(PageUrl::query()
            ->withoutGlobalScopes()
            ->whereIn('id', $pageUrlIds)
            ->pluck('pageable_id')
            ->unique()
            ->values()
            ->all())->toBe([$secondPublishedId])
        ->and(PageUrl::query()
            ->withoutGlobalScopes()
            ->whereIn('pageable_id', [$originalId, $firstPublishedId])
            ->whereNull('deleted_at')
            ->exists())->toBeFalse();

    SetupPageUrlsAction::run($secondPublished);

    expect(PageUrl::query()
        ->withoutGlobalScopes()
        ->whereIn('id', $pageUrlIds)
        ->count())->toBe(count($pageUrlIds));
});

function publishingStudioPageDraftIntegerKey(Page $page): int
{
    $key = $page->getKey();

    if (! is_int($key)) {
        throw new RuntimeException('Expected the publishing page to have an integer key.');
    }

    return $key;
}

it('disables publish while in review and enables after approval', function (): void {
    $live = Page::factory()->withTranslations()->create();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::InReview]);
    $freshLive = publishingStudioTestInstance($live->fresh(), Page::class);
    $draft = publishingStudioTestInstance((new CopyOnWriteAction)->cloneForEdit(
        $freshLive->fill(['name' => 'updated']),
        $workspace,
    ), Page::class);

    $workspace->runInContext(function () use ($draft): void {
        Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
            ->assertActionDisabled('publish');
    });

    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    WorkspaceContext::set($workspace->fresh());

    try {
        $freshDraft = publishingStudioTestInstance($draft->fresh(), Page::class);

        Livewire::test(EditPage::class, ['record' => $freshDraft->getRouteKey()])
            ->assertActionVisible('publish')
            ->assertActionEnabled('publish');
    } finally {
        WorkspaceContext::set(null);
    }
});
