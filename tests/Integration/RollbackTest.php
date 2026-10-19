<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Events\VersionRolledBack;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Tests\Integration\Fixtures\ShadowableDraftableFixture;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
    Schema::dropIfExists('shadowable_draftable_fixtures');
    WorkspaceRegistry::reset();
});

function publishWorkspaceWithFixture(string $uuid, string $name): Version
{
    $workspace = Workspace::factory()->approved()->create();

    WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => $workspace->id,
            'uuid' => $uuid,
            'name' => $name,
        ]);

    return (new Publisher)->publish($workspace);
}

it('rolls back to the previous live version and promotes it', function (): void {
    $firstLiveId = Version::liveId();
    $firstVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'first-release');
    $secondVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'second-release');

    $rollbackRecord = (new Rollback)->rollbackTo($firstVersion, reason: 'regression');
    $freshSecondVersion = publishingStudioTestInstance($secondVersion->fresh(), Version::class);

    expect(Version::liveId())->toBe($firstVersion->id)
        ->and($freshSecondVersion->is_live)->toBeFalse()
        ->and($rollbackRecord->is_live)->toBeFalse()
        ->and($rollbackRecord->rollback_of_version_id)->toBe($firstVersion->id)
        ->and($rollbackRecord->name)->toContain('Rollback')
        ->and($rollbackRecord->notes)->toBe('regression')
        ->and($firstLiveId)->not->toBeNull();
});

it('deletes rows that were introduced by publishes after the target', function (): void {
    $keeperUuid = (string) Str::uuid();
    $extraUuid = (string) Str::uuid();

    $targetVersion = publishWorkspaceWithFixture($keeperUuid, 'keeper');
    publishWorkspaceWithFixture($extraUuid, 'extra');

    (new Rollback)->rollbackTo($targetVersion);

    $liveUuids = WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->where('workspace_id', 0)
        ->pluck('uuid')
        ->all();

    expect($liveUuids)->toContain($keeperUuid)
        ->and($liveUuids)->not->toContain($extraUuid);
});

it('rejects rolling to the current live version', function (): void {
    $liveVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'live');

    (new Rollback)->rollbackTo($liveVersion);
})->throws(LogicException::class);

it('rejects rolling to a version that was never published', function (): void {
    $unpublishedVersion = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->max('number') ?? 0) + 1,
        'name' => 'draft-version',
        'is_live' => false,
        'manifest' => [],
        'published_at' => null,
    ]);

    (new Rollback)->rollbackTo($unpublishedVersion);
})->throws(LogicException::class);

it('rejects rolling back to an empty manifest without deleting live rows', function (): void {
    $liveUuid = (string) Str::uuid();
    publishWorkspaceWithFixture($liveUuid, 'live-release');

    $targetVersion = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->max('number') ?? 0) + 1,
        'name' => 'bad-empty-manifest',
        'is_live' => false,
        'manifest' => [],
        'published_at' => now()->subDay(),
    ]);

    expect(fn (): Version => (new Rollback)->rollbackTo($targetVersion))
        ->toThrow(LogicException::class, 'empty manifest');

    expect(WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->where('workspace_id', 0)
        ->where('uuid', $liveUuid)
        ->exists())->toBeTrue();
});

it('rejects rolling back when the manifest is missing a registered draftable', function (): void {
    $liveUuid = (string) Str::uuid();
    publishWorkspaceWithFixture($liveUuid, 'live-release');

    $targetVersion = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->max('number') ?? 0) + 1,
        'name' => 'bad-incomplete-manifest',
        'is_live' => false,
        'manifest' => ['OtherModel' => [1]],
        'published_at' => now()->subDay(),
    ]);

    expect(fn (): Version => (new Rollback)->rollbackTo($targetVersion))
        ->toThrow(LogicException::class, 'missing manifest entries');

    expect(WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->where('workspace_id', 0)
        ->where('uuid', $liveUuid)
        ->exists())->toBeTrue();
});

it('dispatches VersionRolledBack on success', function (): void {
    Event::fake([VersionRolledBack::class]);

    $firstVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'first');
    publishWorkspaceWithFixture((string) Str::uuid(), 'second');

    (new Rollback)->rollbackTo($firstVersion, reason: 'revert');

    Event::assertDispatched(
        VersionRolledBack::class,
        fn (VersionRolledBack $event): bool => $event->rolledBackTo->is($firstVersion)
            && $event->reason === 'revert',
    );
});

it('records a rollback audit row pointing at the target version', function (): void {
    $firstVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'first');
    publishWorkspaceWithFixture((string) Str::uuid(), 'second');

    $rollbackRecord = (new Rollback)->rollbackTo($firstVersion);

    $fromDb = Version::query()->whereKey($rollbackRecord->id)->first();

    $fromDb = publishingStudioTestInstance($fromDb, Version::class);

    expect($fromDb->rollback_of_version_id)->toBe($firstVersion->id)
        ->and($fromDb->is_live)->toBeFalse()
        ->and($fromDb->published_at)->not->toBeNull();
});

it('is transactional — a failing listener leaves the database untouched', function (): void {
    $firstVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'first');
    $secondVersion = publishWorkspaceWithFixture((string) Str::uuid(), 'second');

    $freshSecondVersion = publishingStudioTestInstance($secondVersion->fresh(), Version::class);
    $secondVersionLiveBefore = $freshSecondVersion->is_live;
    $liveRowCountBefore = WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->where('workspace_id', 0)
        ->count();

    // The service uses DB::transaction; force a failure INSIDE the
    // transaction by registering a database-event listener that throws
    // when the new rollback Version row is being created.
    $wrappedVersions = DB::connection()->getQueryGrammar()->wrapTable('versions');
    $listener = static function (object $event) use ($wrappedVersions): void {
        $sql = property_exists($event, 'sql') ? (string) $event->sql : '';

        throw_if(str_contains($sql, "insert into {$wrappedVersions}"), RuntimeException::class, 'boom from listener');
    };

    DB::listen($listener);

    try {
        (new Rollback)->rollbackTo($firstVersion);
        expect(true)->toBeFalse('expected rollback to throw');
    } catch (RuntimeException $runtimeException) {
        expect($runtimeException->getMessage())->toContain('boom');
    }

    expect(Version::liveId())->toBe($secondVersion->id)
        ->and(publishingStudioTestInstance($secondVersion->fresh(), Version::class)->is_live)->toBe($secondVersionLiveBefore)
        ->and(WorkspaceDraftableFixture::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->count())->toBe($liveRowCountBefore);
});

it('releases obsolete completed claims on rollback while preserving active and snapshot claims', function (): void {
    Schema::create('shadowable_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
        $table->softDeletes();
    });
    WorkspaceRegistry::register(ShadowableDraftableFixture::class);
    $first = Workspace::factory()->approved()->create();
    $historical = ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'uuid' => (string) Str::uuid(), 'name' => 'historical', 'workspace_id' => $first->id,
    ]);
    $target = (new Publisher)->publish($first);
    $historical->refresh();
    $completed = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($historical, $completed);
    (new Publisher)->publish($completed);
    // Reproduce persisted claims from releases before publish-time cleanup.
    ShadowableDraftableFixture::query()->withoutGlobalScopes()->whereKey($historical->id)
        ->update(['shadowed_by_workspace_id' => $completed->id]);
    expect($historical->fresh()?->getAttribute('deleted_at'))->not->toBeNull();
    $active = Workspace::factory()->open()->create();
    $snapshot = Workspace::factory()->approved()->create();
    $claimed = [];
    foreach ([$active, $snapshot] as $owner) {
        $claimed[] = ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'claimed', 'workspace_id' => 0,
            'shadowed_by_workspace_id' => $owner->id,
        ]);
    }

    (new CopyOnWriteAction)->cloneForEdit($claimed[1], $snapshot);
    (new Publisher)->publish($snapshot, makeLive: false);
    $target->update(['manifest' => [
        WorkspaceDraftableFixture::class => [],
        ShadowableDraftableFixture::class => [$historical->id, ...array_map(static fn (ShadowableDraftableFixture $row): int => $row->id, $claimed)],
    ]]);
    (new Rollback)->rollbackTo($target);
    $restored = publishingStudioTestInstance($historical->fresh(), ShadowableDraftableFixture::class);
    expect($restored->getAttribute('deleted_at'))->toBeNull();
    $newWorkspace = Workspace::factory()->open()->create();
    $draft = (new CopyOnWriteAction)->cloneForEdit($restored, $newWorkspace);
    expect($draft->getKey())->not->toBe($historical->id);
    foreach ($claimed as $row) {
        $fresh = publishingStudioTestInstance($row->fresh(), ShadowableDraftableFixture::class);
        expect($fresh->getAttribute('shadowed_by_workspace_id'))->toBe($row->getAttribute('shadowed_by_workspace_id'));
        expect(fn (): Model => (new CopyOnWriteAction)->cloneForEdit($fresh, $newWorkspace))
            ->toThrow(LogicException::class, 'already shadowed');
    }
});
