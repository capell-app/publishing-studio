<?php

declare(strict_types=1);

it('requires authentic populated workflow evidence without unsafe proof metadata', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string) file_get_contents($root . '/docs/screenshots.json'), true, flags: JSON_THROW_ON_ERROR);
    $entries = collect($manifest['entries'])->keyBy('id');

    foreach (['approval-history', 'activity-history', 'compare-readiness', 'rollback-restore', 'live-preview'] as $id) {
        $entry = $entries->get($id);

        expect($entry)->not->toBeNull()
            ->and($entry['required'])->toBeTrue()
            ->and($root . '/../../' . $entry['screenshotPath'])->toBeFile()
            ->and(filesize($root . '/../../' . $entry['screenshotPath']))->toBeGreaterThan(10_000)
            ->and(strtolower($entry['notes']))->not->toContain('optional', 'empty state', 'fixture');
    }

    $encoded = json_encode($manifest, JSON_THROW_ON_ERROR);

    expect($encoded)
        ->not->toMatch('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i')
        ->not->toContain('http://localhost', 'https://localhost', '__(', '{{', 'translation missing');
});

it('keeps the authentic captioned workflow proof in the required order', function (): void {
    $root = dirname(__DIR__, 2) . '/docs/videos/workflow';
    $manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)
        ->toMatchArray([
            'duration_seconds' => 20,
            'authentic_capture' => true,
            'generated_ui' => false,
            'burned_captions' => true,
            'steps' => ['draft', 'review', 'schedule', 'publish', 'rollback'],
        ])
        ->and($root . '/' . $manifest['video'])->toBeFile()
        ->and($root . '/' . $manifest['captions'])->toBeFile();

    foreach ($manifest['frames'] as $frame) {
        expect($root . '/' . $frame)->toBeFile();
    }

    $captions = (string) file_get_contents($root . '/' . $manifest['captions']);

    expect($captions)
        ->toContain('Draft:', 'Review:', 'Schedule:', 'Publish:', 'Rollback:');
});

it('publishes one canonical workflow proof across package documentation', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $canonicalRoot = 'https://docs.capell.app/packages/publishing-studio/videos/workflow';
    $workflowGuide = (string) file_get_contents($packageRoot . '/docs/publishing-workflow.md');
    $overview = (string) file_get_contents($packageRoot . '/docs/overview.admin.md');
    $readme = (string) file_get_contents($packageRoot . '/README.md');

    expect($workflowGuide)
        ->toContain($canonicalRoot . '/publishing-workflow.mp4')
        ->toContain($canonicalRoot . '/publishing-workflow.srt')
        ->toContain($canonicalRoot . '/manifest.json')
        ->and($overview)->toContain($canonicalRoot . '/publishing-workflow.mp4')
        ->and($readme)->toContain($canonicalRoot . '/publishing-workflow.mp4');
});
