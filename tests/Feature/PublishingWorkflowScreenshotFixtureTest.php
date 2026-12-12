<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\ScreenshotManifest;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->actingAsAdmin();
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    $this->beforeApplicationDestroyed(static function () use ($fixture, $path): void {
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    });
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
});

it('prepares real review approval and scheduler states once without sending notifications', function (): void {
    Site::factory()->withTranslations()->create();
    $unrelated = Workspace::factory()->scheduled(now()->addDay())->create(['name' => 'Unrelated winter programme']);
    Notification::fake();
    config()->set('capell.publishing-studio.notifications.enabled', true);
    User::factory()->create()->assignRole([
        Role::findOrCreate(InstallWorkspaceRolesAction::ROLE_REVIEWER, 'web'),
        Role::findOrCreate(InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER, 'web'),
    ]);
    foreach (['in_review' => 'editor-responsibility', 'scheduled' => 'scheduler-metadata'] as $state => $entryId) {
        $this->get(ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', $entryId))
            ->assertRedirect($state === 'scheduled'
                ? '/admin/publishing-studio/scheduled-publishing'
                : '/admin/publishing-studio/workspaces?' . http_build_query(['filters' => ['status' => ['value' => $state]]]));
    }

    $workspaces = Workspace::query()->where('slug', 'like', 'screenshot-workflow-%')->get();
    expect($workspaces)->toHaveCount(3);
    $review = $workspaces->firstWhere('status', WorkspaceStatusEnum::InReview);
    $approved = $workspaces->firstWhere('status', WorkspaceStatusEnum::Approved);
    $scheduled = $workspaces->firstWhere('status', WorkspaceStatusEnum::Scheduled);
    expect($review)->toBeInstanceOf(Workspace::class)
        ->and($approved)->toBeInstanceOf(Workspace::class)
        ->and($scheduled)->toBeInstanceOf(Workspace::class);
    throw_unless($review instanceof Workspace && $approved instanceof Workspace && $scheduled instanceof Workspace, RuntimeException::class);
    expect($review->name)->toBe('Studio programme')
        ->and($review->approvals()->count())->toBe(1)
        ->and($approved->approvals()->count())->toBe(2)
        ->and($scheduled->publish_at)->not->toBeNull()
        ->and($scheduled->unpublish_at)->not->toBeNull()
        ->and($scheduled->embargo_until)->not->toBeNull()
        ->and($scheduled->review_reminder_at)->not->toBeNull();
    Livewire::test(ManagePublishingStudio::class)->mountTableAction('approve', $review)
        ->assertSee('notes', false);
    $this->get(ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', 'approval-history'))->assertOk()
        ->assertSee('Approval history')->assertSee('Copy and links checked; approved for publication.')
        ->assertElementExists('.fi-layout')
        ->assertElementExists('.fi-page .capell-approval-history')
        ->assertContainsElement('a.fi-btn', ['href' => WorkspaceResource::getUrl('index', ['filters' => ['status' => ['value' => 'approved']]])]);
    $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', 'scheduler-metadata');
    $interactions = $entry['beforeWait'] ?? null;
    throw_unless(is_array($interactions), RuntimeException::class, 'The scheduler capture must prepare its visible table search.');
    $search = null;
    foreach ($interactions as $interaction) {
        if (is_array($interaction) && ($interaction['type'] ?? null) === 'fill'
            && ($interaction['selector'] ?? null) === '.fi-ta-search-field input') {
            $search = $interaction['value'] ?? null;
        }
    }

    throw_unless(is_string($search), RuntimeException::class, 'The scheduler capture must fill the real table search.');
    $component = Livewire::test(ScheduledPublishingPage::class)->searchTable($search)
        ->assertSee('Search: ' . $search)->assertDontSee($unrelated->name)
        ->assertSee('Scheduled autumn programme')->assertSee('Unpublish')->assertSee('Embargo')->assertSee('Review Reminder');
    $page = $component->instance();
    throw_unless($page instanceof ScheduledPublishingPage, RuntimeException::class);
    expect($page->getTableRecords())->toHaveCount(4);
    Notification::assertNothingSent();
    expect(config('capell.publishing-studio.notifications.enabled'))->toBeTrue();
});

it('refuses workflow preparation outside its disposable application', function (): void {
    putenv('CAPELL_SCREENSHOT_FIXTURE');
    $this->get('/screenshot-fixtures/publishing-studio/workflow/approved')->assertForbidden();
    $this->get('/screenshot-fixtures/publishing-studio/approval-history')->assertForbidden();
    expect(Workspace::query()->count())->toBe(0);
});

it('opens the review status filter from the prepared capture URL', function (): void {
    Site::factory()->withTranslations()->create();
    $response = $this->get(ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', 'editor-responsibility'));
    $response->assertRedirect();

    $target = $response->headers->get('Location');
    throw_unless(is_string($target), RuntimeException::class, 'Expected a native workspace redirect.');
    parse_str(parse_url($target, PHP_URL_QUERY) ?: '', $query);
    $review = Workspace::query()->where('slug', 'screenshot-workflow-in_review')->sole();
    $others = Workspace::query()->whereKeyNot($review->getKey())->get();

    Livewire::withQueryParams($query)->test(ManagePublishingStudio::class)
        ->assertSuccessful()
        ->assertSet('tableFilters.status.value', 'in_review')
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$review])
        ->assertCanNotSeeTableRecords($others);
});

it('repairs existing workflow page descriptions without changing approvals or draft content', function (): void {
    Site::factory()->withTranslations()->create();
    Notification::fake();
    $url = ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', 'editor-responsibility');
    $this->get($url)->assertRedirect();
    $workspaces = Workspace::query()->where('slug', 'like', 'screenshot-workflow-%')->get();
    expect($workspaces)->toHaveCount(3);
    $before = $workspaces->mapWithKeys(fn (Workspace $workspace): array => [
        $workspace->id => [$workspace->getRawOriginal(), $workspace->approvals()->get()->toArray()],
    ])->all();
    $drafts = Page::query()->withoutGlobalScopes()->whereIn('workspace_id', $workspaces->modelKeys())->get();
    expect($drafts)->toHaveCount(3);
    $draftTranslations = $drafts->map(fn (Page $page): array => $page->translations()->get()->toArray())->all();
    foreach ($workspaces as $workspace) {
        $page = Page::query()->withoutGlobalScopes()->where('workspace_id', 0)->where('shadowed_by_workspace_id', $workspace->id)->sole();
        foreach ($page->translations()->get() as $translation) {
            expect(data_get($translation->meta, 'description'))->toBe('Explore the studio programme, upcoming workshops and plans for the next season.');
            $meta = $translation->meta ?? [];
            unset($meta['description']);
            $translation->update(['meta' => [...$meta, 'retained_note' => 'Keep unrelated page metadata']]);
        }
    }

    $this->get($url)->assertRedirect();
    foreach ($workspaces as $workspace) {
        $page = Page::query()->withoutGlobalScopes()->where('workspace_id', 0)->where('shadowed_by_workspace_id', $workspace->id)->sole();
        foreach ($page->translations()->get() as $translation) {
            expect(data_get($translation->meta, 'description'))->toBe('Explore the studio programme, upcoming workshops and plans for the next season.')
                ->and(data_get($translation->meta, 'retained_note'))->toBe('Keep unrelated page metadata');
        }

        expect([$workspace->fresh()?->getRawOriginal(), $workspace->approvals()->get()->toArray()])->toBe($before[$workspace->id]);
    }

    expect($drafts->map(fn (Page $page): array => $page->translations()->get()->toArray())->all())->toBe($draftTranslations);
    Notification::assertNothingSent();
});
