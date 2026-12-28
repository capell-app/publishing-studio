<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('publishing-studio');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('saves a workspace that was made without approval settings, and shows the one approval it needs', function (): void {
    $workspace = Workspace::factory()->open()->create(['settings' => null]);

    livewire(ManagePublishingStudio::class)
        ->mountAction(TestAction::make('edit')->table($workspace))
        ->assertSchemaStateSet(['settings.required_approval_levels' => 1])
        ->fillForm(['name' => 'Spring release'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($workspace->refresh()->name)->toBe('Spring release')
        ->and($workspace->requiredApprovalLevels())->toBe(1);
});

it('asks for the number of approvals when it was cleared', function (): void {
    $workspace = Workspace::factory()->open()->create(['settings' => ['required_approval_levels' => 3]]);

    livewire(ManagePublishingStudio::class)
        ->mountAction(TestAction::make('edit')->table($workspace))
        ->fillForm(['settings.required_approval_levels' => null])
        ->callMountedAction()
        ->assertHasFormErrors(['settings.required_approval_levels' => 'required']);

    expect($workspace->refresh()->requiredApprovalLevels())->toBe(3);
});
