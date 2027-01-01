<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\ComparePublishingRevisionAction;
use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\Pages\Pages\PageVersionHistoryPage;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\HTMLDocument;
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

test('shows current and revision timestamps in the active locale on the version history timeline', function (string $locale, string $current, string $revision): void {
    $page = Page::factory()->create(['updated_at' => '2026-03-02 14:20:00']);
    PublishingRevision::query()->create([
        'uuid' => (string) Str::uuid(),
        'revisionable_type' => Page::class,
        'revisionable_id' => $page->getKey(),
        'revisionable_uuid' => $page->uuid,
        'version' => 1,
        'event_type' => PublishingRevisionEventEnum::Published,
        'created_at' => '2026-03-01 13:15:00',
    ]);

    $originalLocale = app()->getLocale();
    app()->setLocale($locale);

    try {
        livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
            ->assertSee($current)
            ->assertSee($revision);
    } finally {
        app()->setLocale($originalLocale);
    }
})->with([
    'German' => ['de', '2. März 2026 14:20', '1. März 2026 13:15'],
    'English' => ['en', 'March 2, 2026 2:20 PM', 'March 1, 2026 1:15 PM'],
]);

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

test('the Version history drawer on the edit page links to the revisions with their count', function (): void {
    $page = Page::factory()->create();

    RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Published,
        beforePayload: ['name' => 'Old'],
        afterPayload: ['name' => 'New'],
    );

    // The link sits in the page editor's Version history drawer.
    livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible([EditPage::VERSION_HISTORY_ACTION, 'revisions'])
        ->assertActionHasLabel([EditPage::VERSION_HISTORY_ACTION, 'revisions'], __('capell-admin::button.revisions', [
            'count' => PublishingRevision::query()->where('revisionable_uuid', $page->uuid)->count(),
        ]));
});

test('prioritises content changes over structural identifiers while preserving the immutable revision payload', function (): void {
    $page = Page::factory()->create(['name' => 'Reviewed studio baseline']);
    $before = ['id' => 901, 'uuid' => 'earlier-record', '_lft' => 31, '_rgt' => 32, 'site_id' => 41, 'workspace_id' => 51,
        'name' => 'Scheduled studio release', 'meta' => ['seo' => ['title' => 'Scheduled studio title']]];
    $after = ['id' => 902, 'uuid' => 'restored-record', '_lft' => 33, '_rgt' => 34, 'site_id' => 42, 'workspace_id' => 52,
        'name' => 'Reviewed studio baseline', 'meta' => ['seo' => ['title' => 'Reviewed studio title']]];
    $revision = RecordPublishingRevisionAction::run(
        revisionableType: Page::class,
        revisionableId: (int) $page->getKey(),
        revisionableUuid: $page->uuid,
        eventType: PublishingRevisionEventEnum::Restored,
        beforePayload: $before,
        afterPayload: $after,
    );

    $component = livewire(PageVersionHistoryPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('Scheduled studio release')
        ->assertSee('Reviewed studio baseline')
        ->assertSee('Meta / Seo / Title')
        ->assertSee('Scheduled studio title')
        ->assertSee('Reviewed studio title');
    $document = HTMLDocument::createFromString($component->html(), LIBXML_NOERROR);
    $labels = [];
    foreach ($document->querySelectorAll('h3') as $heading) {
        $text = $heading->textContent;
        throw_unless(is_string($text), LogicException::class, 'Expected a history heading to contain text.');
        $labels[] = trim($text);
    }

    $paragraphTexts = [];
    foreach ($document->querySelectorAll('p') as $paragraph) {
        $text = $paragraph->textContent;
        throw_unless(is_string($text), LogicException::class, 'Expected history paragraph text.');
        $paragraphTexts[] = trim($text);
    }

    expect($paragraphTexts)->toContain('Before this revision', 'After this revision')
        ->not->toContain('Current published value');
    expect($labels)->toContain('Name', 'Meta')
        ->not->toContain('Id')->not->toContain('Uuid')->not->toContain('Lft')->not->toContain('Rgt')->not->toContain('Site Id')->not->toContain('Workspace Id')
        ->and($page->fresh()?->name)->toBe('Reviewed studio baseline')
        ->and($revision->fresh()?->before_payload)->toBe($before)
        ->and($revision->fresh()?->after_payload)->toBe($after)
        ->and(ComparePublishingRevisionAction::run($revision)['changes'])
        ->toHaveKeys(['id', 'uuid', '_lft', '_rgt', 'site_id', 'workspace_id', 'name', 'meta']);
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

// Outcome: before a rollback the person reads which pages go and which stay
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
        $savedOnLive = Page::factory()->create(['name' => 'Saved directly on live']);
        $liveVersion = Version::currentLive();
        expect($liveVersion)->toBeInstanceOf(Version::class);
        $liveVersion?->update([
            'number' => 21,
            'manifest' => [Page::class => [$page->getKey(), $replacement->getKey(), $added->getKey()]],
        ]);

        foreach ([$replacement, $added] as $publishedLater) {
            RecordPublishingRevisionAction::run(
                revisionableType: Page::class,
                revisionableId: (int) $publishedLater->getKey(),
                revisionableUuid: $publishedLater->uuid,
                eventType: PublishingRevisionEventEnum::Published,
                beforePayload: null,
                afterPayload: ['name' => $publishedLater->name],
                version: $liveVersion,
            );
        }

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
                    ->toContain('Content that later releases published is removed from the live site')
                    ->toContain('never released, is kept')
                    ->not->toContain('Nothing is deleted.')
                    ->and($action->getModalSubmitActionLabel())->toBe('Roll back entire release');

                return true;
            })
            ->mountAction('rollbackRelease')
            ->assertActionMounted('rollbackRelease');

        $history->callMountedAction()->assertHasNoActionErrors();

        expect(Version::liveId())->toBe($target->getKey())
            ->and(Page::query()->whereKey($unrelated->getKey())->exists())->toBeTrue()
            ->and(Page::query()->withoutGlobalScopes()->whereKey($replacement->getKey())->whereNull('deleted_at')->exists())->toBeFalse()
            ->and(Page::query()->withoutGlobalScopes()->whereKey($added->getKey())->whereNull('deleted_at')->exists())->toBeFalse()
            ->and(Page::query()->withoutGlobalScopes()->whereKey($savedOnLive->getKey())->exists())->toBeTrue()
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

test('undoes the first release of a page, keeping what was live before it, or says why it cannot', function (bool $recorded): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    $page = Page::factory()->create(['name' => 'As it was']);
    $untouched = Page::factory()->create(['name' => 'Never released']);
    $saved = SaveRecordDraftAction::run($page, ['name' => 'Changed'], User::factory()->create());
    $saved->workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish($saved->workspace->refresh(), bypassChecks: true);

    if (! $recorded) {
        // A site whose first release was published by an older version.
        Version::query()->whereNull('source_workspace_id')->update(['manifest' => '[]']);
    }

    $final = __('capell-publishing-studio::workspace.revisions.first_release_final');
    $history = livewire(PageVersionHistoryPage::class, ['record' => $saved->record->getRouteKey()]);
    $live = static fn (): array => Page::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->pluck('name', 'id')->all();

    if (! $recorded) {
        $history->assertSee($final)->assertActionHidden('rollbackRelease')->assertActionHidden('undoRelease');

        return;
    }

    $history->assertDontSee($final)->assertSee('Undo this release')->assertActionHidden('rollbackRelease')->callAction('undoRelease')->assertHasNoActionErrors()
        ->assertDontSee(__('capell-publishing-studio::workspace.revisions.first_release'));
    expect($live())->toEqual([$page->id => 'As it was', $untouched->id => 'Never released']);
})->with(['recorded' => [true], 'not recorded' => [false]]);
