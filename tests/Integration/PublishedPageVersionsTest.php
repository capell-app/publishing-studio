<?php

declare(strict_types=1);

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Tests\Integration\Fixtures\PageOwnedDraftableFixture;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Repositories\EloquentStoredEventRepository;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

it('records a workspace publish in the page versions store, where it can be compared and restored', function (): void {
    $language = Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en_GB', 'status' => true, 'default' => true]);
    $page = Page::factory()->withTranslations($language, ['title' => 'Opening times', 'content' => 'Open daily.'])->create();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    $beforePublish = resolve(RollbackService::class)->currentVersion($page->uuid);

    $workspace = Workspace::factory()->approved()->create(['name' => 'Winter hours']);
    $translation = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->firstOrFail();
    $translation->content = 'Closed on Mondays.';

    resolve(CopyOnWriteAction::class)->cloneForEdit($translation, $workspace);

    (new Publisher)->publish($workspace, versionName: 'Winter release');

    $published = PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();

    expect($published->versionSource())->toBe(PageVersionSource::Publish)
        ->and($published->label)->toBe('Winter release')
        ->and($published->version)->toBeGreaterThan($beforePublish);

    $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->firstOrFail();
    $change = collect(CompareWithPreviousVersionAction::run($live, $published->version)->fields)->firstWhere('path', 'translations');

    expect(json_encode($change?->before))->toContain('Open daily.')
        ->and(json_encode($change?->after))->toContain('Closed on Mondays.');

    ApplyRollbackAction::run($live->fresh(), $beforePublish);

    expect(Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $live)->where('workspace_id', 0)->firstOrFail()->content)
        ->toBe('Open daily.');
});

it('records nothing in the versions store when a release is saved without going live', function (): void {
    $language = Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en_GB', 'status' => true, 'default' => true]);
    $page = Page::factory()->withTranslations($language, ['title' => 'Draft only', 'content' => 'Unchanged.'])->create();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    $versions = PageRevision::query()->where('page_uuid', $page->uuid)->count();

    $workspace = Workspace::factory()->approved()->create();
    $translation = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->firstOrFail();
    $translation->content = 'Staged.';

    resolve(CopyOnWriteAction::class)->cloneForEdit($translation, $workspace);

    (new Publisher)->publish($workspace, makeLive: false);

    expect(PageRevision::query()->where('page_uuid', $page->uuid)->count())->toBe($versions);
});

function publishedVersionsPage(string $title): Page
{
    $language = Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en_GB', 'status' => true, 'default' => true]);
    $page = Page::factory()->withTranslations($language, ['title' => $title, 'content' => 'Unchanged copy.'])->create();
    SetupPageUrlsAction::run($page);
    $page->load(['translations', 'pageUrls']);
    $page->save();

    return $page;
}

function latestPublishVersion(Page $page): ?PageRevision
{
    return PageRevision::query()
        ->where('page_uuid', $page->uuid)
        ->where('source', PageVersionSource::Publish->value)
        ->orderByDesc('version')
        ->first();
}

it('records a version when a publish changes only the page URL', function (): void {
    $page = publishedVersionsPage('Contact');
    $liveUrl = PageUrl::query()->withoutGlobalScopes()->whereMorphedTo('pageable', $page)->where('workspace_id', 0)->firstOrFail();

    $workspace = Workspace::factory()->approved()->create();
    $liveUrl->url = '/get-in-touch';
    resolve(CopyOnWriteAction::class)->cloneForEdit($liveUrl, $workspace);

    (new Publisher)->publish($workspace, versionName: 'New contact address');

    expect(latestPublishVersion($page)?->label)->toBe('New contact address');
});

it('records a version when a publish changes only a page-owned layout row', function (): void {
    Schema::create('page_owned_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('pageable_type');
        $table->unsignedBigInteger('pageable_id');
        $table->string('container');
        $table->timestamps();
    });
    WorkspaceRegistry::register(PageOwnedDraftableFixture::class);

    try {
        $page = publishedVersionsPage('Pricing');
        $workspace = Workspace::factory()->approved()->create();

        PageOwnedDraftableFixture::query()->withoutGlobalScopes()->create([
            'uuid' => (string) Str::uuid(),
            'workspace_id' => $workspace->id,
            'pageable_type' => $page->getMorphClass(),
            'pageable_id' => $page->id,
            'container' => 'sidebar',
        ]);

        (new Publisher)->publish($workspace, versionName: 'Sidebar offer');

        expect(latestPublishVersion($page)?->label)->toBe('Sidebar offer');
    } finally {
        Schema::dropIfExists('page_owned_draftable_fixtures');
    }
});

it('keeps the live words when a live page is restored while a workspace with a copy of them is open', function (): void {
    $page = publishedVersionsPage('First words');
    $history = resolve(RollbackService::class);
    $first = $history->currentVersion((string) $page->uuid);
    $words = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('language_id', Language::query()->where('code', 'en')->value('id'));
    (clone $words)->toBase()->update(['title' => 'Live now']);
    $workspace = Workspace::factory()->createOne();
    resolve(CopyOnWriteAction::class)->cloneForEdit((clone $words)->sole()->fill(['title' => 'Staged words']), $workspace);

    WorkspaceContext::runWith($workspace, static fn (): mixed => ApplyRollbackAction::run($page->refresh(), $first));

    expect((clone $words)->pluck('title', 'workspace_id')->sortKeys()->all())->toBe([0 => 'Live now', $workspace->id => 'First words'])
        // The words it replaced are kept as a version first.
        ->and(data_get($history->targetStateAt((string) $page->uuid, $first + 1), 'translations.*.title'))->toContain('Staged words');
});

it('rolls the whole publish back when its page version cannot be recorded', function (): void {
    $page = publishedVersionsPage('Opening hours');
    $translation = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->firstOrFail();

    $workspace = Workspace::factory()->approved()->create();
    $translation->content = 'Changed copy.';
    resolve(CopyOnWriteAction::class)->cloneForEdit($translation, $workspace);

    // The event store refuses writes, so recording the page version fails mid-publish.
    $repository = config('event-sourcing.stored_event_repository');

    throw_unless(is_string($repository), RuntimeException::class, 'The event store repository must be configured.');

    app()->bind($repository, fn (): EloquentStoredEventRepository => new class extends EloquentStoredEventRepository
    {
        #[Override]
        public function persist(ShouldBeStored $event, ?string $uuid = null): StoredEvent
        {
            throw new RuntimeException('Versions store unavailable');
        }

        /**
         * @param  array<int, ShouldBeStored>  $events
         * @return LazyCollection<int, StoredEvent>
         */
        #[Override]
        public function persistMany(array $events, ?string $uuid = null): LazyCollection
        {
            throw new RuntimeException('Versions store unavailable');
        }
    });

    expect(fn (): Version => (new Publisher)->publish($workspace, versionName: 'Never live'))
        ->toThrow(RuntimeException::class, 'Versions store unavailable');

    expect($workspace->refresh()->status)->not->toBe(WorkspaceStatusEnum::Published)
        ->and(Version::query()->where('name', 'Never live')->exists())->toBeFalse()
        ->and(Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->firstOrFail()->content)->toBe('Unchanged copy.')
        ->and(latestPublishVersion($page))->toBeNull();
});
