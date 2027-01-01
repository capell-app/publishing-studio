<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    app()->setLocale('de');
    test()->actingAsAdmin();
});

it('says in German that there is no workspace yet', function (): void {
    Livewire::test(ManagePublishingStudio::class)->assertSee('Noch keine Arbeitsbereiche');
});

it('names the fields of a workspace in German', function (): void {
    $workspace = Workspace::factory()->createOne();

    Livewire::test(ManagePublishingStudio::class)
        ->mountAction(TestAction::make(EditAction::class)->table($workspace))
        ->assertMountedActionModalSee(['Beschreibung', 'Farbe']);
});

it('names the number of days in the filter of old drafts in German', function (): void {
    Livewire::test(StaleDraftsPage::class)->assertSee('Tage ohne Änderung');
});
