<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Dashboard\BuildWorkspaceActivityAction;
use Capell\PublishingStudio\Data\Dashboard\WorkspaceMergeData;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
});

it("counts publishing-studio pending the user's approval", function (): void {
    $user = $this->createUserWithRole('super_admin');
    $other = $this->createUser();

    $workspaceA = Workspace::factory()->inReview()->create();
    $workspaceB = Workspace::factory()->inReview()->create();
    $workspaceC = Workspace::factory()->inReview()->create();

    // Workspaces A to C await the user's sign-off.
    // Already approved: not in review, so not counted.
    $workspaceD = Workspace::factory()->approved()->create();
    $this->signOff($workspaceD, $user);

    // Signed off by the user in the current round: not counted.
    $workspaceE = Workspace::factory()->inReview()->create();
    $this->signOff($workspaceE, $user);

    // Signed off by someone else only: still awaiting this user.
    $workspaceF = Workspace::factory()->inReview()->create();
    $this->signOff($workspaceF, $other);

    $result = BuildWorkspaceActivityAction::run($user);

    expect($result->pendingApprovalsCount)->toBe(4);
});

it('counts stuck publishing-studio created more than threshold days ago', function (): void {
    // 2 open publishing-studio created 10 days ago — stuck
    Workspace::factory()->open()->create()->forceFill([
        'created_at' => now()->subDays(10),
    ])->save();

    Workspace::factory()->open()->create()->forceFill([
        'created_at' => now()->subDays(10),
    ])->save();

    // 1 created yesterday — not stuck
    Workspace::factory()->open()->create()->forceFill([
        'created_at' => now()->subDay(),
    ])->save();

    $user = $this->createUserWithRole('super_admin');
    $result = BuildWorkspaceActivityAction::run($user, 7);

    expect($result->stuckCount)->toBe(2);
});

it('excludes published and abandoned publishing-studio from stuck count', function (): void {
    // Published and abandoned publishing-studio created long ago — must not be counted as stuck
    Workspace::factory()->published()->create()->forceFill([
        'created_at' => now()->subDays(30),
    ])->save();

    Workspace::factory()->abandoned()->create()->forceFill([
        'created_at' => now()->subDays(30),
    ])->save();

    $user = $this->createUserWithRole('super_admin');
    $result = BuildWorkspaceActivityAction::run($user, 7);

    expect($result->stuckCount)->toBe(0);
});

it('returns recent merges in descending published_at order', function (): void {
    $user = $this->createUserWithRole('super_admin');

    // Seed 5 published publishing-studio at distinct times
    $workspace1 = Workspace::factory()->published()->create(['published_at' => now()->subHours(5)]);
    $workspace2 = Workspace::factory()->published()->create(['published_at' => now()->subHours(2)]);
    $workspace3 = Workspace::factory()->published()->create(['published_at' => now()->subHours(10)]);
    $workspace4 = Workspace::factory()->published()->create(['published_at' => now()->subHours(1)]);
    $workspace5 = Workspace::factory()->published()->create(['published_at' => now()->subHours(8)]);

    $result = BuildWorkspaceActivityAction::run($user, 7, 5);
    $ids = $result->recentMerges->toCollection()->pluck('workspaceId')->all();

    expect($ids)->toBe([
        $workspace4->id,
        $workspace2->id,
        $workspace1->id,
        $workspace5->id,
        $workspace3->id,
    ]);
});

it('limits recent merges to mergesLimit', function (): void {
    $user = $this->createUserWithRole('super_admin');

    Workspace::factory()->published()->count(10)->create(['published_at' => now()]);

    $result = BuildWorkspaceActivityAction::run($user, 7, 3);

    expect($result->recentMerges->count())->toBe(3);
});

it('each merge data row includes actor name, page count, duration', function (): void {
    $actor = $this->createUser(['name' => 'Alice Editor']);

    $publishedAt = now();
    $createdAt = now()->subDays(4);

    $workspace = Workspace::factory()->published()->create([
        'published_at' => $publishedAt,
        'created_by' => $actor->id,
    ]);
    $workspace->forceFill(['created_at' => $createdAt])->save();

    // 3 pages in this workspace
    Page::factory()->count(3)->create(['workspace_id' => $workspace->id]);

    $user = $this->createUserWithRole('super_admin');
    $result = BuildWorkspaceActivityAction::run($user, 7, 5);

    $merge = $result->recentMerges->toCollection()->first();

    $merge = publishingStudioTestInstance($merge, WorkspaceMergeData::class);

    expect($merge->actorName)->toBe('Alice Editor')
        ->and($merge->pageCount)->toBe(3)
        ->and($merge->durationOpenHours)->toBeGreaterThanOrEqual(4 * 24);
});
