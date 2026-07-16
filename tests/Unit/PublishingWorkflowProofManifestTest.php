<?php

declare(strict_types=1);

it('requires authentic populated workflow evidence without unsafe proof metadata', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = workflowProofJson($root . '/docs/screenshots.json');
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
            ->and(is_file($root . '/../../' . $screenshotPath))->toBeTrue()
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
    $manifest = workflowProofJson($root . '/manifest.json');
    $video = $manifest['video'] ?? null;
    $captionsPath = $manifest['captions'] ?? null;
    $frames = $manifest['frames'] ?? null;
    throw_unless(is_string($video) && is_string($captionsPath) && is_array($frames), RuntimeException::class, 'Expected workflow video manifest paths.');

    expect($manifest)
        ->toMatchArray([
            'schema_version' => 3,
            'duration_seconds' => 20,
            'resolution' => '1920x1080',
            'output_fps' => 30,
            'authentic_capture' => true,
            'generated_ui' => false,
            'generated_composition' => true,
            'burned_captions' => true,
            'has_audio' => false,
            'no_music_or_sound_effects' => true,
            'public_safe' => true,
            'steps' => ['draft', 'review', 'schedule', 'publish', 'rollback'],
        ])
        ->and(is_file($root . '/' . $video))->toBeTrue()
        ->and(filesize($root . '/' . $video))->toBeGreaterThan(100_000)
        ->and(hash_file('sha256', $root . '/' . $video))->toBe($manifest['video_sha256'])
        ->and(is_file($root . '/' . $captionsPath))->toBeTrue()
        ->and(hash_file('sha256', $root . '/' . $captionsPath))->toBe($manifest['captions_sha256'])
        ->and(data_get($manifest, 'qa.black_frames'))->toBe([])
        ->and(data_get($manifest, 'qa.sensitive_identifiers_masked'))->toBeTrue()
        ->and(data_get($manifest, 'qa.unsafe_schedule_capture_replaced'))->toBeTrue()
        ->and(data_get($manifest, 'provenance.renderer.sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(data_get($manifest, 'approvals.automated_audit.status'))->toBe('approved')
        ->and(data_get($manifest, 'approvals.automated_audit.report_sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(data_get($manifest, 'approvals.visual_review.status'))->toBe('approved')
        ->and(data_get($manifest, 'approvals.privacy_review.status'))->toBe('approved')
        ->and($manifest['privacy_corrections'])->toHaveCount(3);

    foreach ($frames as $frame) {
        expect(is_file($root . '/' . (is_string($frame) ? $frame : '')))->toBeTrue();
    }

    foreach (data_get($manifest, 'captioned_frames', []) as $frame) {
        expect(is_file($root . '/' . (is_string($frame) ? $frame : '')))
            ->toBeTrue()
            ->and(filesize($root . '/' . (is_string($frame) ? $frame : '')))->toBeGreaterThan(10_000);
    }

    $captions = workflowProofContents($root . '/' . $captionsPath);

    expect($captions)
        ->toContain('Draft:', 'Review:', 'Schedule:', 'Publish:', 'Rollback:')
        ->not->toContain('real change');

    foreach (preg_split('/\\R/', $captions) ?: [] as $line) {
        if ($line === '' || preg_match('/^\\d+$|^\\d{2}:\\d{2}:\\d{2},/', $line) === 1) {
            continue;
        }

        expect(mb_strlen($line))->toBeLessThanOrEqual(52)
            ->and(str_word_count($line))->toBeGreaterThan(1);
    }
});

it('reports invalid workflow proof JSON as a runtime failure', function (): void {
    try {
        workflowProofJson('data://text/plain,%7Binvalid');
    } catch (RuntimeException $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(JsonException::class);

        return;
    }

    throw new RuntimeException('Expected invalid workflow proof JSON to throw a runtime exception.');
});

function workflowProofContents(string $path): string
{
    $contents = file_get_contents($path);

    if (! is_string($contents)) {
        throw new RuntimeException("Expected workflow proof contents at {$path}.");
    }

    return $contents;
}

/** @return array<string, mixed> */
function workflowProofJson(string $path): array
{
    try {
        $decoded = json_decode(workflowProofContents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException("Expected valid workflow proof JSON at {$path}.", previous: $exception);
    }

    if (! is_array($decoded)) {
        throw new RuntimeException("Expected workflow proof JSON object at {$path}.");
    }

    return $decoded;
}
