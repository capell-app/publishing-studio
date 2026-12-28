<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Columns\TextColumn;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('wraps long text, so that the columns after it stay on the screen', function (string $column): void {
    test()->actingAsAdmin();

    Livewire::test(ManagePublishingStudio::class)
        ->assertOk()
        ->assertTableColumnExists($column, static fn (TextColumn $column): bool => $column->canWrap());
})->with(['the description below the name' => ['name'], 'the latest review note' => ['latestApproval.notes']]);
