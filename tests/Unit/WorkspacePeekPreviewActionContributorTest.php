<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\WorkspacePeekPreviewAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspacePeekPreviewActionContributor;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

it('contributes the workspace modal preview action', function (): void {
    CapellCore::forcePackageInstalled('capell-app/filament-peek');

    $actions = (new WorkspacePeekPreviewActionContributor)->actions();

    expect($actions)
        ->toHaveCount(1)
        ->and($actions[0])->toBeInstanceOf(WorkspacePeekPreviewAction::class);
});

it('lists workspaces without the preview button when Filament Peek is not installed', function (): void {
    CapellCore::forcePackageInstalled('capell-app/filament-peek', false);
    Role::findOrCreate('super_admin');
    $admin = $this->createUser();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
    $workspace = Workspace::factory()->create(['name' => 'Spring campaign']);

    expect((new WorkspacePeekPreviewActionContributor)->actions())->toBe([]);

    Livewire::test(ManagePublishingStudio::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$workspace])
        ->assertTableActionDoesNotExist('workspacePeekPreview');
});
