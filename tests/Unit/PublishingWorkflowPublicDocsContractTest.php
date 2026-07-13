<?php

declare(strict_types=1);

it('publishes one canonical workflow proof across package documentation', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $canonicalRoot = 'https://docs.capell.app/packages/publishing-studio/videos/workflow';

    expect(file_get_contents($packageRoot . '/docs/publishing-workflow.md'))
        ->toContain($canonicalRoot . '/publishing-workflow.mp4')
        ->toContain($canonicalRoot . '/publishing-workflow.srt')
        ->toContain($canonicalRoot . '/manifest.json')
        ->and(file_get_contents($packageRoot . '/docs/overview.admin.md'))
        ->toContain($canonicalRoot . '/publishing-workflow.mp4')
        ->and(file_get_contents($packageRoot . '/README.md'))
        ->toContain($canonicalRoot . '/publishing-workflow.mp4');
});
