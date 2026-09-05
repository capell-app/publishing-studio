<?php

declare(strict_types=1);

use Capell\Core\Testing\Data\CompanionPackageContractData;
use Capell\Core\Testing\ExtensionTestHarness;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;

it('passes the shared package manifest contract suite', function (): void {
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
    ));

    $summary = ExtensionTestHarness::forPath($root)->summary();

    expect($summary['package'])->toBe('capell-app/publishing-studio')
        ->and($summary['migrations'])->toBeTrue()
        ->and($summary['providers'])->toBeGreaterThan(0);
});
