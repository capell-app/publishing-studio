<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Filament\Resources\Pages\Pages\PageVersionHistoryPage;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('renders successfully', function (): void {
    $page = Page::factory()->create();

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful();
});

test('accessible via the page resource url', function (): void {
    $page = Page::factory()->create();

    get(PageResource::getUrl('history', ['record' => $page]))
        ->assertSuccessful();
});

test('shows no published revisions prompt when page has no revision rows', function (): void {
    $page = Page::factory()->create();

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-publishing-studio::workspace.revisions.empty'));
});

test('lists published revisions in the timeline', function (): void {
    $page = Page::factory()->create(['name' => 'Published page']);

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'Old page'],
        afterPayload: ['name' => 'Published page'],
        notes: 'release notes',
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-publishing-studio::workspace.revisions.version_label', ['version' => 1]))
        ->assertSee('release notes')
        ->assertDontSee(__('capell-publishing-studio::workspace.revisions.empty'));
});

test('auto-selects the latest published revision on mount', function (): void {
    $page = Page::factory()->create();

    $revision = RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'Old'],
        afterPayload: ['name' => 'New'],
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('selectedRevisionId', $revision->id);
});

test('selectRevision updates the selected revision id', function (): void {
    $page = Page::factory()->create();

    $first = RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'First'],
        afterPayload: ['name' => 'Second'],
    );

    $second = RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Restored,
        beforePayload: ['name' => 'Second'],
        afterPayload: ['name' => 'First'],
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('selectedRevisionId', $second->id)
        ->call('selectRevision', $first->id)
        ->assertSet('selectedRevisionId', $first->id);
});

test('version history action exists on edit page with revision count in label', function (): void {
    $page = Page::factory()->create();

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'Old'],
        afterPayload: ['name' => 'New'],
    );

    livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionExists('revisions')
        ->assertActionHasLabel('revisions', __('capell-admin::button.revisions', [
            'count' => PublishingRevision::query()->where('revisionable_uuid', $page->uuid)->count(),
        ]));
});

test('presents nested revision changes with human-readable paths and raw details behind a disclosure', function (): void {
    $page = Page::factory()->create();

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: [
            'content' => [
                ['heading' => 'Old heading'],
            ],
        ],
        afterPayload: [
            'content' => [
                ['heading' => 'New heading'],
            ],
        ],
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('Content / #1 / Heading')
        ->assertSee('Old heading')
        ->assertSee('New heading')
        ->assertSee(__('capell-publishing-studio::workspace.revisions.raw_details'));
});

test('presents cast JSON page attributes as nested history changes', function (): void {
    $page = Page::factory()->create([
        'meta' => [
            'seo' => [
                'title' => 'Old SEO title',
            ],
        ],
    ]);

    $beforePayload = RecordPublishingRevisionAction::payloadFor($page);

    $page->setAttribute('meta', [
        'seo' => [
            'title' => 'New SEO title',
        ],
    ]);

    $afterPayload = RecordPublishingRevisionAction::payloadFor($page);

    expect($beforePayload['meta'])->toBe([
        'seo' => [
            'title' => 'Old SEO title',
        ],
    ])->and($afterPayload['meta'])->toBe([
        'seo' => [
            'title' => 'New SEO title',
        ],
    ]);

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: $beforePayload,
        afterPayload: $afterPayload,
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('Meta / Seo / Title')
        ->assertSee('Old SEO title')
        ->assertSee('New SEO title')
        ->assertSee(__('capell-publishing-studio::workspace.revisions.raw_details'));
});

test('presents legacy JSON revision payloads as nested history changes', function (): void {
    $page = Page::factory()->create();

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: [
            'meta' => '{"seo":{"title":"Old stored title"}}',
        ],
        afterPayload: [
            'meta' => '{"seo":{"title":"New stored title"}}',
        ],
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('Meta / Seo / Title')
        ->assertSee('Old stored title')
        ->assertSee('New stored title');
});

test('shows restore on the history surface only for a non-live published target', function (): void {
    $page = Page::factory()->create();
    $target = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 1,
        'name' => 'Earlier release',
        'is_live' => false,
        'manifest' => [Page::class => [$page->getKey()]],
        'published_at' => now()->subDay(),
    ]);

    $revision = RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'Before'],
        afterPayload: ['name' => 'Earlier release'],
        version: $target,
    );

    livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('selectedRevisionId', $revision->id)
        ->assertActionVisible('rollbackRelease')
        ->assertSee(__('capell-publishing-studio::workspace.revisions.rollback_release_action'));
});

test('restore action enforces the publishing rollback permission at its domain boundary', function (): void {
    $page = Page::factory()->create();
    $revision = PublishingRevision::query()->create([
        'uuid' => (string) Str::uuid(),
        'revisionable_type' => Page::class,
        'revisionable_id' => $page->getKey(),
        'revisionable_uuid' => $page->uuid,
        'version' => 1,
        'event_type' => PublishingRevisionEventEnum::Published,
    ]);
    $this->actingAsUser();
    $user = $this->authenticatedUser();

    expect(fn (): Version => RollbackPublishingReleaseAction::run($revision, $user))
        ->toThrow(AuthorizationException::class);

    expect($user->can(PublishingStudioPermission::RollbackWorkspace->value))->toBeFalse();
});

test('page history discloses and performs a rollback of the entire release including unrelated content', function (): void {
    $registeredDraftables = WorkspaceRegistry::all();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Page::class);

    try {
        $page = Page::factory()->create(['name' => 'Selected page']);
        $unrelated = Page::factory()->create(['name' => 'Earlier unrelated page']);
        $target = Version::query()->create([
            'uuid' => (string) Str::uuid(),
            'number' => 20,
            'name' => 'Earlier whole release',
            'is_live' => false,
            'manifest' => [Page::class => [$page->getKey(), $unrelated->getKey()]],
            'published_at' => now()->subDay(),
        ]);
        $unrelated->delete();
        $replacement = Page::factory()->create(['name' => 'Later unrelated page']);
        $added = Page::factory()->create(['name' => 'Added after the target release']);
        $liveVersion = Version::currentLive();
        expect($liveVersion)->toBeInstanceOf(Version::class);
        $liveVersion?->update([
            'manifest' => [Page::class => [$page->getKey(), $replacement->getKey(), $added->getKey()]],
        ]);

        RecordPublishingRevisionAction::run(
            revisionableType: Page::class,
            revisionableId: (int) $page->getKey(),
            revisionableUuid: $page->uuid,
            eventType: PublishingRevisionEventEnum::Published,
            beforePayload: ['name' => 'Before'],
            afterPayload: ['name' => 'Selected page'],
            version: $target,
        );

        $history = livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
            ->assertActionHasLabel('rollbackRelease', 'Roll back entire release')
            ->assertActionExists('rollbackRelease', function (Action $action): bool {
                expect($action->getModalHeading())->toBe('Roll back release 20?')
                    ->and($action->getModalDescription())
                    ->toContain('This affects all published content in the release, including other pages.')
                    ->toContain('Content added after this release will be permanently deleted from the live site.')
                    ->not->toContain('Nothing is deleted.')
                    ->and($action->getModalSubmitActionLabel())->toBe('Roll back entire release');

                return true;
            })
            ->mountAction('rollbackRelease')
            ->assertActionMounted('rollbackRelease');

        $history->callMountedAction()->assertHasNoActionErrors();

        expect(Version::liveId())->toBe($target->getKey())
            ->and(Page::query()->whereKey($unrelated->getKey())->exists())->toBeTrue()
            ->and(Page::query()->withoutGlobalScopes()->whereKey($replacement->getKey())->exists())->toBeFalse()
            ->and(Page::query()->withoutGlobalScopes()->whereKey($added->getKey())->exists())->toBeFalse()
            ->and(Version::query()->where('rollback_of_version_id', $target->getKey())->exists())->toBeTrue();
    } finally {
        WorkspaceRegistry::reset();

        foreach ($registeredDraftables as $registeredDraftable) {
            WorkspaceRegistry::register(
                $registeredDraftable->modelClass,
                $registeredDraftable->cloneInto(...),
                $registeredDraftable->finalizeOnPublish(...),
            );
        }
    }
});
