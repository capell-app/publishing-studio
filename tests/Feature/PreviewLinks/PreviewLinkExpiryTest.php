<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\Pages\ManagePreviewLinks;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('uses translated empty state copy when no visible preview links exist', function (): void {
    Permission::findOrCreate('View:Workspace');

    $allowedSite = Site::factory()->create();
    $blockedSite = Site::factory()->create();
    $viewer = publishingStudioTestInstance(
        test()->createUserWithPermission('View:Workspace'),
        User::class,
    );
    Role::findOrCreate('publishing-studio-site-viewer');
    $viewer->assignRoleForSite($allowedSite, 'publishing-studio-site-viewer');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($allowedSite->getKey());
    $viewer->unsetRelation('roles');

    $workspace = Workspace::factory()->create();
    Page::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'site_id' => $blockedSite->getKey(),
    ]);
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->getKey(),
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    test()->actingAs($viewer);

    $component = livewire(ManagePreviewLinks::class)
        ->assertOk()
        ->assertCountTableRecords(0);

    $page = $component->instance();
    throw_unless($page instanceof ManagePreviewLinks, RuntimeException::class, 'Expected the ManagePreviewLinks component.');

    $table = $page->getTable();

    expect($table->getEmptyStateHeading())->toBe('No preview links found')
        ->and($table->getEmptyStateDescription())
        ->toBe('Preview links issued from visible workspaces will appear here.')
        ->and(PreviewLink::query()->whereKey($link->getKey())->exists())->toBeTrue();
});

it('extend action bumps expires_at by 24 hours', function (): void {
    $workspace = Workspace::factory()->create();
    $originalExpiresAt = CarbonImmutable::now()->addHour();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => $originalExpiresAt,
    ]);

    livewire(ManagePreviewLinks::class)
        ->callTableAction('extend', $link)
        ->assertHasNoTableActionErrors();

    $freshLink = publishingStudioTestInstance(PreviewLink::query()->find($link->id), PreviewLink::class);
    $expectedExpiresAt = $originalExpiresAt->addMinutes(1440);

    expect($freshLink->expires_at->timestamp)->toBe($expectedExpiresAt->timestamp);
});

it('extend action leaves the token unchanged', function (): void {
    $workspace = Workspace::factory()->create();
    $originalToken = PreviewLink::generateToken();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => $originalToken,
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    livewire(ManagePreviewLinks::class)
        ->callTableAction('extend', $link)
        ->assertHasNoTableActionErrors();

    $freshLink = publishingStudioTestInstance(PreviewLink::query()->find($link->id), PreviewLink::class);

    expect($freshLink->token)->toBe($originalToken);
});

it('extend action is disabled for a revoked preview link', function (): void {
    $workspace = Workspace::factory()->create();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subHour(),
        'expires_at' => CarbonImmutable::now()->addHour(),
        'revoked_at' => CarbonImmutable::now()->subMinutes(5),
    ]);

    livewire(ManagePreviewLinks::class)
        ->assertTableActionDisabled('extend', $link);
});

it('extend action is enabled for an expired but non-revoked preview link', function (): void {
    $workspace = Workspace::factory()->create();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subDays(2),
        'expires_at' => CarbonImmutable::now()->subHour(),
    ]);

    livewire(ManagePreviewLinks::class)
        ->assertTableActionEnabled('extend', $link);
});
