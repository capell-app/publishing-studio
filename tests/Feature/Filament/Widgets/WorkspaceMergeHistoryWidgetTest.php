<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget as WorkspaceMergeHistoryWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    Role::findOrCreate(config('capell.roles.developer', 'developer'));
});

it('renders for the configured widget role', function (): void {
    $this->actingAsAdmin();

    livewire(WorkspaceMergeHistoryWidget::class)->assertOk();
});

it('denies visibility to a developer without the configured widget role', function (): void {
    $this->actingAsRole(config()->string('capell.roles.developer', 'developer'));

    expect(WorkspaceMergeHistoryWidget::canView())->toBeFalse();
});

it('renders the timestamp of a recently published workspace', function (): void {
    $this->actingAsAdmin();
    $this->travelTo(CarbonImmutable::parse('2026-10-12 09:00:00', 'UTC'));
    Workspace::factory()->published()->createOne([
        'name' => 'Workshop launch',
        'published_at' => now()->subMinute(),
    ]);

    livewire(WorkspaceMergeHistoryWidget::class)
        ->assertSuccessful()
        ->assertSee('Workshop launch')
        ->assertSee('1 minute ago');
});
