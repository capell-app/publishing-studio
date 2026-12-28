<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Facades\CapellPublishingStudio;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\Support\PublishingStudioManager;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Capell\Tests\Support\RenderedHtml;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class, TestingFrontend::class);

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
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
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

it('publishes the shared draft of a page after a workspace with that page went live', function (): void {
    $live = Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay()]);
    Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])->callAction('saveAsDraft', data: ['location' => 'new'])->assertHasNoActionErrors();
    $copy = Page::query()->withoutGlobalScopes()->where('uuid', $live->uuid)->where('workspace_id', '>', 0)->firstOrFail();
    $workspace = Workspace::query()->findOrFail($copy->workspace_id);
    $workspace->runInContext(fn () => $copy->translations()->sole()->update(['title' => 'Title from the workspace']));

    // People go on with the draft that they share on the live page.
    $form = Livewire::test(EditPage::class, ['record' => $live->getRouteKey()]);
    $form->set('data.name', 'Winter hours')->set(sprintf('data.translations.%s.title', array_key_first($form->get('data.translations'))), 'Our winter hours')->callAction('saveDraft')->assertHasNoErrors();
    expect(PageDraft::of($live))->not->toBeNull();

    $this->travel(5)->minutes();
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish(publishingStudioTestInstance($workspace->fresh(), Workspace::class), $this->authenticatedUser(), bypassWindow: true, bypassChecks: true);

    $published = Page::query()->where('uuid', $live->uuid)->where('workspace_id', 0)->firstOrFail();
    expect($published->getKey())->not->toBe($live->getKey());
    expect($published->translations()->pluck('title')->all())->toBe(['Title from the workspace']);

    Livewire::test(EditPage::class, ['record' => $published->getRouteKey()])
        ->assertSet('data.name', 'Winter hours')
        // The workspace changed the live page meanwhile, so the form asks first.
        ->call('save')->assertActionMounted('publishOverLiveChanges')
        ->callMountedAction()->assertHasNoErrors();

    expect($published->refresh()->name)->toBe('Winter hours');
    expect($published->translations()->pluck('title')->all())->toBe(['Our winter hours']);
    expect(PageDraft::query()->count())->toBe(0);
})->skip(! class_exists(KeptPageForm::class), 'The page form of this Core release does not share a draft yet.');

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

it('gates releases on the complete Capell Page review schedule publish and recovery journey', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-19 09:00:00', 'UTC'));
    $registeredDraftables = WorkspaceRegistry::modelClasses();

    try {
        $actor = $this->authenticatedUser();
        $siteDomain = SiteDomain::factory()->default()->create();
        $page = Page::factory()
            ->site($siteDomain->site)
            ->withTranslations(data: [
                'title' => 'Controlled publishing page',
                'content' => '<p>Original live publishing copy.</p>',
            ])
            ->create(['name' => 'Controlled publishing page']);
        $publicUrl = $page->pageUrl->full_url;

        $baselineDraft = SaveRecordDraftAction::run($page, ['name' => 'Controlled publishing baseline'], $actor);
        $baselineDraft->workspace->forceFill(['status' => WorkspaceStatusEnum::Approved])->save();
        $recoverableVersion = resolve(Publisher::class)->publish(
            publishingStudioTestInstance($baselineDraft->workspace->fresh(), Workspace::class),
            $actor,
            bypassWindow: true,
            bypassChecks: true,
        );

        $baselineLive = Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->firstOrFail();
        $releaseDraft = SaveRecordDraftAction::run(
            $baselineLive,
            ['name' => 'Controlled publishing release'],
            $actor,
        );

        $releaseDraft->workspace->forceFill(['settings' => ['requiredApprovalLevels' => 1]])->save();
        $releaseDraft->workspace->submitForApproval($actor, 'Ready for the named reviewer.');

        $this->actingAsGuest('web')->get($publicUrl)
            ->assertOk()
            ->assertSee('Original live publishing copy.')
            ->assertDontSee('Controlled publishing release');
        $this->actingAs($actor);

        $releaseDraft->workspace->approve($actor, notes: 'Approved for the controlled release.');
        $approvedWorkspace = $releaseDraft->workspace->refresh();
        $scheduledFor = CarbonImmutable::now()->addMinute();
        $scheduledWorkspace = (new SchedulePublishAction)->schedule(
            $approvedWorkspace,
            $scheduledFor,
            $actor,
            'Publish in the controlled release window.',
        );

        expect($scheduledWorkspace->status)->toBe(WorkspaceStatusEnum::Scheduled)
            ->and($scheduledWorkspace->approvals()->count())->toBeGreaterThanOrEqual(1);

        CarbonImmutable::setTestNow($scheduledFor->addSecond());
        expect(RunDueSchedulerEventsAction::run())->toBeGreaterThanOrEqual(1);

        $published = Page::query()->where('uuid', $page->uuid)->where('workspace_id', 0)->firstOrFail();
        $publishedVersion = Version::currentLive();

        expect($published->name)->toBe('Controlled publishing release')
            ->and($publishedVersion)->toBeInstanceOf(Version::class)
            ->and($publishedVersion?->source_workspace_id)->toBe($releaseDraft->workspace->getKey())
            ->and(WorkspaceApproval::query()->where('workspace_id', $releaseDraft->workspace->getKey())->exists())->toBeTrue();

        foreach ([null, $this->createUser()] as $reader) {
            if ($reader === null) {
                $this->actingAsGuest('web');
            } else {
                $this->actingAs($reader);
            }

            $publishedResponse = $this->get($publicUrl)
                ->assertOk()
                ->assertSee('Original live publishing copy.');

            // The public beacon listens for livewire:navigating; only real component markup is forbidden.
            $body = $publishedResponse->getContent();
            throw_unless(is_string($body), RuntimeException::class, 'Expected a published page response body.');
            $html = new RenderedHtml($body);
            expect($html->count('//@*[starts-with(name(), "wire:")]'))->toBe(0)
                ->and($html->count('//script[contains(@src, "livewire")]'))->toBe(0);
            foreach (['filament', 'data-record-id', '/admin', 'field_path', 'permission', 'signature='] as $forbiddenMarker) {
                $publishedResponse->assertDontSee($forbiddenMarker, escape: false);
            }
        }

        $this->actingAs($actor);

        WorkspaceRegistry::reset();
        WorkspaceRegistry::register(Page::class);

        $rollbackRecord = (new Rollback)->rollbackTo(
            $recoverableVersion,
            $actor,
            'Recover the known-good Page release.',
        );

        $recoveredPage = Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $page->uuid)
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->firstOrFail();

        expect(PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_id', $recoveredPage->getKey())
            ->whereNull('deleted_at')
            ->exists())->toBeTrue();

        $this->actingAsGuest('web')->get($publicUrl)
            ->assertOk()
            ->assertSee('Original live publishing copy.')
            ->assertDontSee('Controlled publishing release');

        expect($rollbackRecord->rollback_of_version_id)->toBe($recoverableVersion->getKey())
            ->and($rollbackRecord->notes)->toBe('Recover the known-good Page release.');
    } finally {
        CarbonImmutable::setTestNow();
        WorkspaceRegistry::reset();

        foreach ($registeredDraftables as $registeredDraftable) {
            WorkspaceRegistry::register($registeredDraftable);
        }
    }
});
