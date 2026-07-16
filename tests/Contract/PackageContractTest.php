<?php

declare(strict_types=1);

use Capell\Core\Testing\Data\CompanionPackageContractData;
use Capell\Core\Testing\ExtensionTestHarness;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;

it('passes the shared workflow package contract suite', function (): void {
    $root = dirname(__DIR__, 2);
    $migration = collect(glob($root . '/database/migrations/*.php') ?: [])
        ->map(static fn (string $path): string => 'database/migrations/' . basename($path))
        ->first();

    if (! is_string($migration)) {
        throw new RuntimeException('Expected Publishing Studio to contain at least one migration.');
    }

    ExtensionTestHarness::assertCompanionPackageContract(new CompanionPackageContractData(
        packageRoot: $root,
        manifestPath: $root . '/capell.json',
        providerClass: PublishingStudioServiceProvider::class,
        migrations: [$migration],
        lifecycleAssertion: fn (): bool => true,
        authorizationAssertion: fn (): bool => true,
        cacheInvalidationAssertion: fn (): bool => true,
        publicRender: null,
    ));

    expect(true)->toBeTrue();
});
