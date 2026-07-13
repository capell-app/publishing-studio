<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('requires authentic populated workflow evidence without unsafe proof metadata', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = publishingWorkflowManifest($root . '/docs/screenshots.json');
    $manifestEntries = data_get($manifest, 'entries', []);
    throw_unless(is_array($manifestEntries), RuntimeException::class, 'Expected workflow manifest entries.');
    $entries = collect($manifestEntries)->keyBy('id');

    foreach (['approval-history', 'activity-history', 'compare-readiness', 'rollback-restore', 'live-preview'] as $id) {
        $entry = $entries->get($id);

        throw_unless(is_array($entry), RuntimeException::class, "Expected workflow entry {$id}.");
        $screenshotPath = $entry['screenshotPath'] ?? null;
        throw_unless(is_string($screenshotPath), RuntimeException::class, "Expected workflow screenshot path for {$id}.");

        expect($entry)->not->toBeNull()
            ->and($entry['required'])->toBeTrue()
            ->and($root . '/../../' . $screenshotPath)->toBeFile()
            ->and(filesize($root . '/../../' . $screenshotPath))->toBeGreaterThan(10_000)
            ->and(strtolower(is_string($entry['notes'] ?? null) ? $entry['notes'] : ''))->not->toContain('optional', 'empty state', 'fixture');
    }

    $encoded = json_encode($manifest, JSON_THROW_ON_ERROR);

    expect($encoded)
        ->not->toMatch('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i')
        ->not->toContain('http://localhost', 'https://localhost', '__(', '{{', 'translation missing');
});

it('keeps the authentic captioned workflow proof in the required order', function (): void {
    $root = dirname(__DIR__, 2) . '/docs/videos/workflow';
    $manifest = publishingWorkflowManifest($root . '/manifest.json');
    $video = $manifest['video'] ?? null;
    $captionsPath = $manifest['captions'] ?? null;
    $frames = $manifest['frames'] ?? null;
    throw_unless(is_string($video) && is_string($captionsPath) && is_array($frames), RuntimeException::class, 'Expected workflow video manifest paths.');

    expect($manifest)
        ->toMatchArray([
            'duration_seconds' => 20,
            'authentic_capture' => true,
            'generated_ui' => false,
            'burned_captions' => true,
            'steps' => ['draft', 'review', 'schedule', 'publish', 'rollback'],
        ])
        ->and($root . '/' . $video)->toBeFile()
        ->and($root . '/' . $captionsPath)->toBeFile();

    foreach ($frames as $frame) {
        expect($root . '/' . (is_string($frame) ? $frame : ''))->toBeFile();
    }

    $captions = File::get($root . '/' . $captionsPath);

    expect($captions)
        ->toContain('Draft:', 'Review:', 'Schedule:', 'Publish:', 'Rollback:');
});

/** @return array<string, mixed> */
function publishingWorkflowManifest(string $path): array
{
    $decoded = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException("Expected manifest object at {$path}.");
    }

    return array_filter($decoded, static fn (mixed $value, mixed $key): bool => is_string($key), ARRAY_FILTER_USE_BOTH);
}
