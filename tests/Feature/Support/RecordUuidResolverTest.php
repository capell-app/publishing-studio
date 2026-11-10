<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Tests\Integration\Fixtures\UuidlessDraftableFixture;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::create('uuidless_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0);
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
        $table->string('name');
        $table->timestamps();
    });

    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(UuidlessDraftableFixture::class);
});

afterEach(function (): void {
    Schema::dropIfExists('uuidless_draftable_fixtures');
    WorkspaceRegistry::reset();
});

it('saves UUID-less drafts and retains the key identity when rolling back', function (): void {
    $user = User::factory()->create();
    $live = UuidlessDraftableFixture::query()->create(['name' => 'Live name']);

    $saved = SaveRecordDraftAction::run($live, ['name' => 'Draft name'], $user);

    expect($saved->record->getAttribute('name'))->toBe('Draft name')
        ->and($saved->record->getAttribute('workspace_id'))->toBe($saved->workspace->id)
        ->and($saved->record->getAttributes())->not->toHaveKey('uuid')
        ->and($live->fresh()?->getAttribute('name'))->toBe('Live name');

    $target = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->orderByDesc('number')->first()->number ?? 0) + 1,
        'name' => 'UUID-less target',
        'is_live' => false,
        'published_at' => now()->subMinute(),
        'manifest' => [UuidlessDraftableFixture::class => [$live->getKey()]],
    ]);
    $extra = UuidlessDraftableFixture::query()->create(['name' => 'Later addition']);

    (new Rollback)->rollbackTo($target);

    $revision = PublishingRevision::query()
        ->where('revisionable_type', UuidlessDraftableFixture::class)
        ->where('revisionable_id', $live->getKey())
        ->sole();

    expect($revision->revisionable_uuid)->toBe((string) $live->id)
        ->and($live->fresh()?->getAttribute('name'))->toBe('Live name')
        // Created directly on live, not by a release: a rollback leaves it alone.
        ->and($extra->fresh()?->getAttribute('name'))->toBe('Later addition');
});

it('leaves an unpersisted model without a UUID alone without querying', function (): void {
    $source = new WorkspaceDraftableFixture(['name' => 'Unsaved name']);
    WorkspaceRegistry::register(WorkspaceDraftableFixture::class);
    $workspace = Workspace::factory()->create();
    $attributes = $source->getAttributes();
    $connection = $source->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $uuid = RecordUuidResolver::resolve($source);
        $clone = WorkspaceRegistry::get(WorkspaceDraftableFixture::class)->cloneInto($source, $workspace);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    expect($uuid)->toBeNull()
        ->and($queries)->toBe([])
        ->and($source->getAttributes())->toBe($attributes)
        ->and($clone->getAttributes())->not->toHaveKey('uuid')
        ->and($clone->getAttribute('name'))->toBe('Unsaved name');
});

it('resolves identity per connection and sees a UUID column added at runtime', function (): void {
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->unsignedBigInteger('workspace_id')->default(0);
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
        $table->timestamps();
    });
    config()->set('database.connections.uuid_resolution_other', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    $other = DB::connection('uuid_resolution_other');

    try {
        $other->getSchemaBuilder()->create('workspace_draftable_fixtures', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('workspace_id')->default(0);
            $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
            $table->timestamps();
        });
        $live = WorkspaceDraftableFixture::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'With UUID',
        ]);
        $partial = WorkspaceDraftableFixture::query()->select(['id', 'name'])->whereKey($live->getKey())->sole();
        $partial->setAttribute('id', $live->id + 1000);
        $partial->setAttribute('name', 'Dirty name');
        $attributes = $partial->getAttributes();
        $dirty = $partial->getDirty();
        $uuidless = UuidlessDraftableFixture::query()->create(['name' => 'Without UUID']);
        $otherRecord = new WorkspaceDraftableFixture;
        $otherRecord->setConnection('uuid_resolution_other');
        $otherRecord->fill(['name' => 'Other connection']);
        $otherRecord->save();
        expect(RecordUuidResolver::resolve($partial))->toBe($live->getAttribute('uuid'))
            ->and(RecordUuidResolver::resolve($uuidless))->toBeNull()
            ->and(RecordUuidResolver::resolve($otherRecord))->toBeNull();

        $other->getSchemaBuilder()->table('workspace_draftable_fixtures', function (Blueprint $table): void {
            $table->uuid('uuid')->nullable();
        });
        $addedUuid = (string) Str::uuid();
        $other->table('workspace_draftable_fixtures')->where('id', $otherRecord->getKey())->update(['uuid' => $addedUuid]);

        expect(RecordUuidResolver::resolve($otherRecord))->toBe($addedUuid)
            ->and($partial->getAttributes())->toBe($attributes)
            ->and($partial->getDirty())->toBe($dirty);
    } finally {
        DB::purge('uuid_resolution_other');
        Schema::dropIfExists('workspace_draftable_fixtures');
    }
});
