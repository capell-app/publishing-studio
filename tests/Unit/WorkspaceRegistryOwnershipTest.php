<?php

declare(strict_types=1);

use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;

it('starts each application boot with an empty draftable registry', function (): void {
    $leaked = new class extends Model {};
    WorkspaceRegistry::register($leaked::class);
    expect(WorkspaceRegistry::isRegistered($leaked::class))->toBeTrue();

    app()->register(PublishingStudioServiceProvider::class, true);

    expect(WorkspaceRegistry::isRegistered($leaked::class))->toBeFalse();
});
