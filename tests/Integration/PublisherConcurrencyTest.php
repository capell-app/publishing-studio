<?php

declare(strict_types=1);

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

beforeEach(function (): void {
    WorkspaceRegistry::reset();
});

afterEach(function (): void {
    WorkspaceRegistry::reset();
});

it('stops when another release goes live between reading the live version and locking it', function (): void {
    $initialLive = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->max('number') ?? 0) + 1,
        'name' => 'Initial live',
        'is_live' => true,
        'manifest' => [],
        'published_at' => now(),
    ]);

    $workspace = Workspace::factory()->approved()->create([
        'base_version_id' => $initialLive->id,
    ]);

    $publisher = new class extends Publisher
    {
        public int $lockOverrideId = 0;

        protected function lockCurrentLiveVersionId(): int
        {
            return $this->lockOverrideId;
        }
    };

    $publisher->lockOverrideId = $initialLive->id + 1;

    expect(fn (): Version => $publisher->publish($workspace))
        ->toThrow(StaleWorkspaceException::class);
});

it('treats a disappearing live version as stale', function (): void {
    $initialLive = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => (Version::query()->max('number') ?? 0) + 1,
        'name' => 'Initial live',
        'is_live' => true,
        'manifest' => [],
        'published_at' => now(),
    ]);

    $workspace = Workspace::factory()->approved()->create([
        'base_version_id' => $initialLive->id,
    ]);

    $publisher = new class extends Publisher
    {
        protected function lockCurrentLiveVersionId(): ?int
        {
            return null;
        }
    };

    expect(fn (): Version => $publisher->publish($workspace))
        ->toThrow(StaleWorkspaceException::class);
});

it('says that nothing was published when the database ends one of two releases', function (): void {
    // Bug caught: on MySQL one of two people who published at the same moment got a server error.
    $workspace = Workspace::factory()->approved()->create();
    $versions = Version::query()->count();

    $publisher = new class extends Publisher
    {
        protected function nextVersionNumber(): int
        {
            throw new DeadlockException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        }
    };

    Exceptions::fake([RecordInUseException::class]);

    expect(fn (): Version => $publisher->publish($workspace))
        ->toThrow(RecordInUseException::class, __('capell-publishing-studio::workspace.record_in_use.busy_publishing'))
        ->and(Version::query()->count())->toBe($versions)
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($workspace->fresh()?->status)->toBe(WorkspaceStatusEnum::Approved);

    Exceptions::assertReportedCount(1);
});

it('does not say that nothing was published when the database refuses work after the release was kept', function (): void {
    // Bug caught: the person was told that nothing was published while the release was live.
    $workspace = Workspace::factory()->approved()->create();

    $publisher = new class extends Publisher
    {
        protected function nextVersionNumber(): int
        {
            DB::afterCommit(static function (): never {
                throw new DeadlockException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            });

            return parent::nextVersionNumber();
        }
    };

    expect(fn (): Version => $publisher->publish($workspace))->toThrow(DeadlockException::class)
        ->and($workspace->fresh()?->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(Version::query()->where('is_live', true)->count())->toBe(1);
});
