<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Widgets\WorkspaceActivityFilamentWidget as WorkspaceActivityWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    Role::findOrCreate('super_admin');
});

it('renders for an admin', function (): void {
    $user = $this->createUser();
    $user->assignRole('super_admin');

    $this->actingAs($user);

    livewire(WorkspaceActivityWidget::class)->assertOk();
});

it('renders a recently published workspace timestamp', function (): void {
    $user = $this->createUser();
    $user->assignRole('super_admin');
    Workspace::factory()->published()->create([
        'name' => 'Northstar launch',
        'published_at' => now()->subMinute(),
    ]);

    $this->actingAs($user);

    livewire(WorkspaceActivityWidget::class)
        ->assertOk()
        ->assertSee('Workspace activity')
        ->assertSee('Pending your approval')
        ->assertSee('Recent merges')
        ->assertSee('Northstar launch')
        ->assertSee('1 minute ago');
});
