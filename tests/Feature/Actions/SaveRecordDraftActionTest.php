<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\ListPublishingRevisionsAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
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

it('saves a live record into a workspace draft without mutating live', function (): void {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();

    $live = WorkspaceDraftableFixture::query()->create([
        'workspace_id' => 0,
        'uuid' => $uuid,
        'name' => 'Live name',
    ]);

    $result = SaveRecordDraftAction::run($live, ['name' => 'Draft name'], $user);

    $freshLive = publishingStudioTestInstance($live->fresh(), WorkspaceDraftableFixture::class);

    expect($result->workspace)->toBeInstanceOf(Workspace::class)
        ->and($result->record)->toBeInstanceOf(WorkspaceDraftableFixture::class)
        ->and($result->record->getAttribute('workspace_id'))->toBe($result->workspace->id)
        ->and($result->record->getAttribute('uuid'))->toBe($uuid)
        ->and($result->record->getAttribute('name'))->toBe('Draft name')
        ->and($freshLive->getAttribute('name'))->toBe('Live name')
        ->and($freshLive->getAttribute('shadowed_by_workspace_id'))->toBe($result->workspace->id);
});

it('keeps revision history empty until the draft workspace is published', function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);

    $user = User::factory()->create();
    $uuid = (string) Str::uuid();

    $live = WorkspaceDraftableFixture::query()->create([
        'workspace_id' => 0,
        'uuid' => $uuid,
        'name' => 'Live name',
    ]);

    expect(ListPublishingRevisionsAction::run($live))->toBeEmpty();

    $result = SaveRecordDraftAction::run($live, ['name' => 'Published name'], $user);
    $result->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    $freshWorkspace = publishingStudioTestInstance($result->workspace->fresh(), Workspace::class);
    resolve(Publisher::class)->publish($freshWorkspace, $user, bypassWindow: true);

    $published = WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->where('uuid', $uuid)
        ->where('workspace_id', 0)
        ->firstOrFail();

    expect($published->getAttribute('name'))->toBe('Published name')
        ->and(ListPublishingRevisionsAction::run($published))->toHaveCount(1);
});

it('reuses the existing workspace draft for a partial-select live record', function (): void {
    $user = User::factory()->create();
    $live = WorkspaceDraftableFixture::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Live name',
    ]);
    $first = SaveRecordDraftAction::run($live, ['name' => 'First draft'], $user);
    $partial = WorkspaceDraftableFixture::query()
        ->select(['id', 'name', 'workspace_id', 'shadowed_by_workspace_id'])
        ->whereKey($live->getKey())->sole();
    $partial->setAttribute('name', 'Unsaved local name');

    $attributes = $partial->getAttributes();
    $dirty = $partial->getDirty();

    $second = SaveRecordDraftAction::run($partial, ['name' => 'Updated draft'], $user, $first->workspace);

    expect($second->record->getKey())->toBe($first->record->getKey())
        ->and($second->record->getAttribute('uuid'))->toBe($live->getAttribute('uuid'))
        ->and($second->record->getAttribute('name'))->toBe('Updated draft')
        ->and(WorkspaceDraftableFixture::query()->withoutGlobalScopes()
            ->where('workspace_id', $first->workspace->id)->count())->toBe(1)
        ->and($partial->getAttributes())->toBe($attributes)
        ->and($partial->getDirty())->toBe($dirty)
        ->and($live->fresh()?->getAttribute('name'))->toBe('Live name');
});

it('keeps UUID identity and dirty attributes when default-cloning a partial select', function (): void {
    $live = WorkspaceDraftableFixture::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Live name',
    ]);
    $workspace = Workspace::factory()->create();
    $partial = WorkspaceDraftableFixture::query()
        ->select(['id', 'name', 'workspace_id', 'shadowed_by_workspace_id'])
        ->whereKey($live->getKey())->sole();
    $partial->setAttribute('name', 'Unsaved local name');

    $attributes = $partial->getAttributes();
    $dirty = $partial->getDirty();

    $clone = WorkspaceRegistry::get(WorkspaceDraftableFixture::class)->cloneInto($partial, $workspace);

    expect($clone->getAttributes()['uuid'] ?? null)->toBe($live->getAttribute('uuid'))
        ->and($clone->getAttribute('name'))->toBe('Unsaved local name')
        ->and($clone->getAttribute('workspace_id'))->toBe($workspace->id)
        ->and($clone->exists)->toBeFalse()
        ->and($partial->getAttributes())->toBe($attributes)
        ->and($partial->getDirty())->toBe($dirty);

    $clone->save();

    expect($clone->fresh()?->getAttribute('uuid'))->toBe($live->getAttribute('uuid'))
        ->and($live->fresh()?->getAttribute('name'))->toBe('Live name');
});

it('default-clones a loaded UUID without querying the database', function (): void {
    $live = WorkspaceDraftableFixture::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Live name',
    ]);
    $workspace = Workspace::factory()->create();
    $connection = $live->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $clone = WorkspaceRegistry::get(WorkspaceDraftableFixture::class)->cloneInto($live, $workspace);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    expect($clone->getAttribute('uuid'))->toBe($live->getAttribute('uuid'))
        ->and($queries)->toBe([]);
});
