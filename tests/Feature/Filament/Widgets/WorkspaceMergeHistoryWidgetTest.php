<?php

declare(strict_types=1);

use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget as WorkspaceMergeHistoryWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

it('renders for the configured widget role', function (): void {
    $this->actingAsAdmin();

    livewire(WorkspaceMergeHistoryWidget::class)->assertOk();
});

it('denies visibility to a person with developer tools switched on but without the configured widget role', function (): void {
    $this->actingAs($this->createUser([DeveloperTools::COLUMN => true]));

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
