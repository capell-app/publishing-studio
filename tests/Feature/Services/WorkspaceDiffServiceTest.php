<?php

declare(strict_types=1);

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Services\WorkspaceDiffService;
use Capell\PublishingStudio\Support\WorkspaceDiffPresenter;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(WorkspaceDraftableFixture::class);
});

afterEach(function (): void {
    Schema::dropIfExists('workspace_draftable_fixtures');
    WorkspaceRegistry::reset();
});

it('dashboard-dashboard_reports modified rows with only changed attributes', function (): void {
    $workspace = Workspace::factory()->open()->create();
    $uuid = (string) Str::uuid();

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => 0,
            'uuid' => $uuid,
            'name' => 'live-name',
        ]);

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => $workspace->id,
            'uuid' => $uuid,
            'name' => 'edited-name',
        ]);

    $entries = (new WorkspaceDiffService)->diff($workspace);

    expect($entries->all())->toHaveCount(1);
    $entry = $entries->first();
    throw_unless(is_array($entry));

    expect($entry['kind'])->toBe('modified')
        ->and($entry['changes'])->toHaveKey('name')
        ->and($entry['changes']['name'])->toMatchArray([
            'before' => 'live-name',
            'after' => 'edited-name',
        ]);
});

it('dashboard-dashboard_reports added rows with no live counterpart', function (): void {
    $workspace = Workspace::factory()->open()->create();

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => $workspace->id,
            'uuid' => (string) Str::uuid(),
            'name' => 'brand-new',
        ]);

    $entries = (new WorkspaceDiffService)->diff($workspace);

    expect($entries->all())->toHaveCount(1);
    $entry = $entries->first();
    throw_unless(is_array($entry));

    expect($entry['kind'])->toBe('added');
});

it('omits rows whose only differences are ignored columns', function (): void {
    $workspace = Workspace::factory()->open()->create();
    $uuid = (string) Str::uuid();

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => 0,
            'uuid' => $uuid,
            'name' => 'same-name',
        ]);

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => $workspace->id,
            'uuid' => $uuid,
            'name' => 'same-name',
        ]);

    $entries = (new WorkspaceDiffService)->diff($workspace);

    expect($entries->all())->toHaveCount(0);
});

it('renders an HTML side-by-side diff for long text', function (): void {
    $before = "The quick brown fox\njumps over the lazy dog";
    $after = "The quick red fox\njumps over the sleepy dog";

    $html = (new WorkspaceDiffService)->renderHtmlDiff($before, $after);

    expect($html)->toContain('<table')
        ->and($html)->toContain('diff');
});

it('renderHtmlDiff coerces nulls into empty strings without throwing', function (): void {
    $html = (new WorkspaceDiffService)->renderHtmlDiff(null, 'hello world');

    expect($html)->toBeString()->not->toBeEmpty();
});

it('presents meaningful editor fields without internal identifiers or tree metadata', function (): void {
    $diffs = collect([[
        'model' => WorkspaceDraftableFixture::class,
        'uuid' => (string) Str::uuid(),
        'workspace_id' => 42,
        'kind' => 'modified',
        'attributes' => [
            'uuid' => ['status' => 'changed', 'before' => 'old', 'after' => 'new'],
            '_lft' => ['status' => 'changed', 'before' => 1, 'after' => 2],
            'admin' => ['status' => 'changed', 'before' => false, 'after' => true],
            'created_by' => ['status' => 'changed', 'before' => null, 'after' => 1],
            'meta' => ['status' => 'changed', 'before' => [], 'after' => ['internal' => true]],
            'site_id' => ['status' => 'unchanged', 'value' => 1],
            'name' => ['status' => 'changed', 'before' => 'Live title', 'after' => 'Draft title'],
        ],
    ]]);

    $presented = (new WorkspaceDiffPresenter)->present($diffs)->sole();
    throw_unless(is_array($presented), RuntimeException::class, 'Expected a presented workspace diff.');

    expect($presented['label'])->toBe('Workspace Draftable Fixture: Draft title')
        ->and($presented['attributes'])->toHaveKey('name')
        ->and(data_get($presented, 'attributes.name.label'))->toBe('Name')
        ->and($presented['attributes'])->not->toHaveKeys(['uuid', '_lft', 'admin', 'created_by', 'meta', 'site_id']);
});
