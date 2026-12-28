<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\BuildPageReviewRowsAction;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Contracts\PageDraftCopier;
use Capell\MigrationAssistant\Contracts\PageImportTargetResolver;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\ResolutionMapBuilder;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\MigrationAssistant\Services\Import\Resolvers\RelationMatchResolverRegistry;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\PublishingStudioMigrationAssistantContextResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageImportTargetResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageUrlCollisionDetector;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('forces live context when no export source workspace is selected', function (): void {
    $workspace = Workspace::factory()->create();
    WorkspaceContext::set($workspace);

    $result = (new PublishingStudioMigrationAssistantContextResolver)->wrap(
        fn (): ?int => WorkspaceContext::currentId(),
    );

    expect($result)->toBeNull()
        ->and(WorkspaceContext::current()?->id)->toBe($workspace->id);
});

it('maps selected live page ids to workspace draft ids for workspace exports', function (): void {
    $workspace = Workspace::factory()->create();
    $uuid = (string) Str::uuid();

    $livePage = Page::factory()->create([
        'uuid' => $uuid,
        'workspace_id' => 0,
        'shadowed_by_workspace_id' => $workspace->id,
    ]);

    $workspacePage = Page::factory()->create([
        'uuid' => $uuid,
        'workspace_id' => $workspace->id,
        'shadowed_by_workspace_id' => 0,
    ]);

    $resolvedIds = (new PublishingStudioMigrationAssistantContextResolver)->resolvePageIds(
        [$livePage->getKey()],
        $workspace->id,
    );

    expect($resolvedIds)->toBe([$workspacePage->getKey()]);
});

it('exports workspace draft pages when a source workspace is selected', function (): void {
    $workspace = Workspace::factory()->create();
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $livePage = Page::factory()
        ->recycle($site)
        ->create([
            'name' => 'Live page',
            'uuid' => $uuid,
            'workspace_id' => 0,
            'shadowed_by_workspace_id' => $workspace->id,
        ]);

    Page::factory()
        ->recycle($site)
        ->create([
            'name' => 'Workspace page',
            'uuid' => $uuid,
            'workspace_id' => $workspace->id,
            'shadowed_by_workspace_id' => 0,
        ]);

    $path = new PageExportService(new PublishingStudioMigrationAssistantContextResolver)->exportPages(
        [$livePage->getKey()],
        new ExportOptions(includeMedia: false, sourceWorkspace: $workspace->id),
    );

    $package = (new PackageReader)->read($path);
    $pageEntry = collect($package->payload)
        ->first(fn (string $contents, string $entryPath): bool => str_starts_with($entryPath, 'pages/'));

    $pagePayload = json_decode((string) $pageEntry, true, 512, JSON_THROW_ON_ERROR);

    expect($pagePayload['attributes']['name'] ?? null)->toBe('Workspace page');
});

it('runs page imports inside the target workspace context', function (): void {
    $workspace = Workspace::factory()->create();
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [
            'pages/imported.json' => json_encode([
                'type' => 'page',
                'uuid' => (string) Str::uuid(),
                'id' => 123,
                'attributes' => [
                    'name' => 'Workspace imported page',
                    'layout_id' => $layout->getKey(),
                    'blueprint_id' => $type->getKey(),
                    'site_id' => $site->getKey(),
                    'parent_id' => null,
                ],
                'owned_relations' => ['page_urls' => []],
                'shared_relations' => [
                    'layout' => ['ref' => 'layout:' . $layout->getKey()],
                    'type' => ['ref' => 'type:' . $type->getKey()],
                    'site' => ['ref' => 'site:' . $site->getKey()],
                ],
                'media_bindings' => [],
            ], JSON_THROW_ON_ERROR),
        ],
    );

    $map = new ResolutionMap(
        resolved: [
            'layout:' . $layout->getKey() => new MatchResolution(localId: (int) $layout->getKey(), strategy: 'key'),
            'type:' . $type->getKey() => new MatchResolution(localId: (int) $type->getKey(), strategy: 'key'),
            'site:' . $site->getKey() => new MatchResolution(localId: (int) $site->getKey(), strategy: 'slug'),
        ],
        unresolved: [],
    );

    $report = new PageImportService(new PublishingStudioMigrationAssistantContextResolver)->import(
        $package,
        $map,
        $workspace->id,
    );

    $page = Page::query()->withoutGlobalScopes()->whereKey($report->createdPageIds[0])->firstOrFail();

    expect($report->isSuccess())->toBeTrue()
        ->and((int) $page->workspace_id)->toBe((int) $workspace->id);
});

it('drafts an update to a live page when a page is re-imported into a workspace', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create(['name' => 'Exported name']);
    PageUrl::factory()->create([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'site_id' => $site->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'url' => '/re-imported',
        'type' => null,
    ]);

    $package = (new PackageReader)->read((new PageExportService)->exportPages([$page->getKey()], new ExportOptions(includeMedia: false)));
    $map = new ResolutionMapBuilder(resolve(RelationMatchResolverRegistry::class))->build($package->payload);
    $uuid = new BuildPageReviewRowsAction()->run($package, $map)[0]->uuid;
    $page->forceFill(['name' => 'Edited since export'])->saveQuietly();
    $workspace = Workspace::factory()->create();

    $report = new PageImportService(new PublishingStudioMigrationAssistantContextResolver)->import(
        $package,
        $map,
        $workspace->id,
        pageDecisions: [$uuid => ['action' => PageReviewRow::ACTION_UPDATE]],
    );

    expect($report->errors)->toBe([])
        ->and($report->createdPageIds)->toBe([])
        ->and($report->updatedPageIds)->toHaveCount(1);

    $draft = Page::query()->withoutGlobalScopes()->whereKey($report->updatedPageIds[0])->firstOrFail();

    expect((int) $draft->workspace_id)->toBe((int) $workspace->id)
        ->and($draft->name)->toBe('Exported name')
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->firstOrFail()->name)->toBe('Edited since export');
});

it('leaves a live page alone when the draft cannot take a copy of it', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create(['name' => 'Exported name']);
    PageUrl::factory()->create([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'site_id' => $site->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'url' => '/re-imported',
        'type' => null,
    ]);

    $package = (new PackageReader)->read((new PageExportService)->exportPages([$page->getKey()], new ExportOptions(includeMedia: false)));
    $map = new ResolutionMapBuilder(resolve(RelationMatchResolverRegistry::class))->build($package->payload);
    $uuid = new BuildPageReviewRowsAction()->run($package, $map)[0]->uuid;
    $page->forceFill(['name' => 'Edited since export'])->saveQuietly();
    $workspace = Workspace::factory()->create();

    // An older Publishing Studio does not copy a page for an import. Its words, tags and pictures would go live.
    app()->offsetUnset(PageDraftCopier::class);

    $report = new PageImportService(new PublishingStudioMigrationAssistantContextResolver)->import(
        $package,
        $map,
        $workspace->id,
        pageDecisions: [$uuid => ['action' => PageReviewRow::ACTION_UPDATE]],
    );

    expect($report->errors)->toHaveCount(1)
        ->and($report->errors[0])->toContain('Update Publishing Studio, then import again')
        ->and($report->updatedPageIds)->toBe([])
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->firstOrFail()->name)->toBe('Edited since export');
});

it('binds a page import target resolver that creates import workspaces', function (): void {
    $resolver = resolve(PageImportTargetResolver::class);

    expect($resolver)->toBeInstanceOf(PublishingStudioPageImportTargetResolver::class);

    $target = $resolver->create('Recovered pages');
    $workspace = Workspace::query()->findOrFail($target->id);

    expect($target->type)->toBe('publishing_studio_workspace')
        ->and($target->legacyWorkspaceId)->toBe((int) $workspace->getKey())
        ->and($workspace->name)->toBe('Recovered pages');
});

it('does not resolve a deleted import workspace as a valid target', function (): void {
    $workspace = Workspace::factory()->create();
    $session = new ImportSession;
    $session->target_id = $workspace->getKey();
    $session->target_label = 'Deleted workspace';

    $workspace->delete();

    $target = (new PublishingStudioPageImportTargetResolver)->resolve($session);

    expect($target->id)->toBeNull()
        ->and($target->type)->toBe('publishing_studio_workspace');
});

it('binds workspace-aware page URL collision detection', function (): void {
    $site = Site::factory()->create();

    DB::table('page_urls')->insert([
        'workspace_id' => 999,
        'site_id' => $site->getKey(),
        'language_id' => 1,
        'url' => '/draft-conflict',
        'status' => 'draft',
        'pageable_type' => 'page',
        'pageable_id' => 42,
        'type' => 'alias',
        'is_manual' => 0,
        'status_code' => 200,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $detector = resolve(PageCollisionDetector::class);

    expect($detector)->toBeInstanceOf(PublishingStudioPageUrlCollisionDetector::class)
        ->and($detector->detect([
            ['site_id' => (int) $site->getKey(), 'language_id' => 1, 'url' => '/draft-conflict'],
        ], (int) $site->getKey()))
        ->toBe([
            PageReviewRow::COLLISION_URL_WORKSPACE,
            ['URL "/draft-conflict" is already claimed by another workspace.'],
            PageReviewRow::ACTION_SKIP,
        ]);
});

it('lets a page be imported again after the draft that had it is discarded', function (): void {
    // Bug caught: a discarded draft kept its addresses, so the same file could never be imported again.
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->create();
    $page = Page::factory()->recycle($site)->create();
    PageUrl::factory()->create([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->id,
        'site_id' => $site->id,
        'language_id' => Language::factory()->create()->id,
        'url' => '/discarded',
        'type' => null,
        'workspace_id' => $workspace->id,
    ]);
    $state = static fn (): string => resolve(PageCollisionDetector::class)->detect([['site_id' => $site->id, 'language_id' => null, 'url' => '/discarded']], $site->id)[0];

    expect($state())->toBe(PageReviewRow::COLLISION_URL_WORKSPACE);

    $workspace->delete();

    expect($state())->toBe(PageReviewRow::COLLISION_NONE);
});

it('looks for URL conflicts on the target site, not the site ID the package was exported from', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $page = Page::factory()->recycle($otherSite)->create();
    PageUrl::factory()->create([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'site_id' => $otherSite->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'url' => '/elsewhere',
        'type' => null,
    ]);
    $urls = [['site_id' => (int) $otherSite->getKey(), 'language_id' => null, 'url' => '/elsewhere']];

    expect(resolve(PageCollisionDetector::class)->detect($urls, (int) $site->getKey())[0])
        ->toBe(PageReviewRow::COLLISION_NONE);
});

it('keeps imported WordPress drafts private in the live Publishing Studio context', function (string $status): void {
    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $blueprint = Blueprint::factory()->create();
    $package = new PackageReadResult(archivePath: '', manifest: [], integrity: [], payload: [
        'pages/wordpress.json' => json_encode([
            'id' => 9001,
            'attributes' => ['id' => 9001, 'name' => 'Unpublished WordPress page', 'visible_from' => '2020-01-01 00:00:00', 'meta' => ['status' => $status]],
            'shared_relations' => ['site' => ['ref' => 'site:target'], 'layout' => ['ref' => 'layout:target'], 'type' => ['ref' => 'type:target']],
        ], JSON_THROW_ON_ERROR),
    ]);
    $map = new ResolutionMap(resolved: [
        'site:target' => new MatchResolution(localId: $site->id, strategy: 'manual'),
        'layout:target' => new MatchResolution(localId: $layout->id, strategy: 'manual'),
        'type:target' => new MatchResolution(localId: $blueprint->id, strategy: 'manual'),
    ], unresolved: []);
    $report = new PageImportService(new PublishingStudioMigrationAssistantContextResolver)->import($package, $map);
    expect($report->errors)->toBe([]);
    $page = Page::query()->withoutGlobalScopes()->findOrFail($report->createdPageIds[0]);
    expect(PublishSentinel::isDraftValue($page->visible_from))->toBeTrue()
        ->and($page->meta['status'] ?? null)->toBe($status);
})->with(['draft', 'private', 'pending']);
