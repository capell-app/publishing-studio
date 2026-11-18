<?php

declare(strict_types=1);

it('defines Capell Pages as the supported launch scope', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $overview = file_get_contents($packageRoot . '/docs/overview.admin.md');
    $extensionContract = file_get_contents($packageRoot . '/docs/publishing-studio-draftable-contract.md');

    // The listing and README copy is edited freely, so only the maintained admin overview is pinned.
    expect($overview)
        ->toContain('Capell Pages')
        ->toContain('supported launch scope')
        ->toContain('extension contract');

    expect($extensionContract)
        ->toContain('Custom draftable models are an extension contract')
        ->toContain('not part of Publishing Studio’s supported launch scope');
});
