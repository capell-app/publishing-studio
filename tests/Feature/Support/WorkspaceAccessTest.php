<?php

declare(strict_types=1);

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\Tests\Fixtures\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Regression coverage for actorCanUseWorkspace's page-less-workspace branch.
 *
 * It previously returned true for ANY authenticated non-global actor whenever
 * a workspace had zero linked Page rows (nothing yet to derive a site from),
 * bypassing site-assignment checks entirely. That branch now only admits the
 * workspace's own creator — matching the transient window between a workspace
 * being created and its first page being attached.
 */
it('denies a page-less workspace to a non-global actor who did not create it', function (): void {
    $creator = User::factory()->create();
    $otherActor = User::factory()->create();

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create();

    expect($workspace->created_by)->toBe($creator->getKey())
        ->and(WorkspaceAccess::actorCanUseWorkspace($otherActor, $workspace))->toBeFalse();
});

it('allows a page-less workspace to its own creator', function (): void {
    $creator = User::factory()->create();

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create();

    expect(WorkspaceAccess::actorCanUseWorkspace($creator, $workspace))->toBeTrue();
});

it('allows a page-less workspace to a global actor regardless of who created it', function (): void {
    Role::findOrCreate('super_admin', 'web');

    $creator = User::factory()->create();
    $globalActor = User::factory()->create();
    $globalActor->assignRole('super_admin');

    test()->actingAs($creator);
    $workspace = Workspace::factory()->create();

    expect(WorkspaceAccess::actorCanUseWorkspace($globalActor, $workspace))->toBeTrue();
});

it('denies a page-less workspace with no recorded creator to any non-global actor', function (): void {
    $actor = User::factory()->create();

    // No actingAs before create() — created_by stays null (legacy/system rows).
    $workspace = Workspace::factory()->create();

    expect($workspace->created_by)->toBeNull()
        ->and(WorkspaceAccess::actorCanUseWorkspace($actor, $workspace))->toBeFalse();
});
