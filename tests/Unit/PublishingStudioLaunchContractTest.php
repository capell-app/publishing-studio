<?php

declare(strict_types=1);

it('defines Capell Pages as the supported launch scope', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $manifest = file_get_contents($packageRoot . '/capell.json');
    $narrative = file_get_contents($packageRoot . '/docs/readme-narrative.json');
    $overview = file_get_contents($packageRoot . '/docs/overview.admin.md');
    $extensionContract = file_get_contents($packageRoot . '/docs/publishing-studio-draftable-contract.md');

    foreach ([$manifest, $narrative, $overview] as $buyerFacingSource) {
        expect($buyerFacingSource)
            ->toContain('Capell Pages')
            ->toContain('supported launch scope')
            ->toContain('extension contract');
    }

    expect($extensionContract)
        ->toContain('Custom draftable models are an extension contract')
        ->toContain('not part of Publishing Studio’s supported launch scope');
});
