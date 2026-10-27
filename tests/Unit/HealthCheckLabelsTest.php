<?php

declare(strict_types=1);

use Capell\PublishingStudio\Health\PublishingStudioHealthCheck;

it('keeps diagnostic identities while naming checks by package and purpose', function (): void {
    $results = PublishingStudioHealthCheck::runDiagnostics();
    $existingIds = [
        'legacy.publishing.studio.storage.tables',
        'legacy.publishing.studio.publish.readiness.checks',
    ];

    expect($results)->not->toBeEmpty();

    foreach ($results as $result) {
        expect($result->label)->toStartWith('Publishing Studio: ')
            ->not->toMatch('/morph|contributor|registry|binding|runtime surfaces/i');
        expect($existingIds)->toContain($result->id);
    }
});
