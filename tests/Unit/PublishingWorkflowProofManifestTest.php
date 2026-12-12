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
            ->and(strtolower(is_string($entry['notes'] ?? null) ? $entry['notes'] : ''))->not->toContain('optional')->not->toContain('empty state');
    }

    $encoded = json_encode($manifest, JSON_THROW_ON_ERROR);

    expect($encoded)
        ->not->toMatch('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i')
        ->not->toContain('http://localhost')->not->toContain('https://localhost')->not->toContain('__(')->not->toContain('{{')->not->toContain('translation missing');
});

it('keeps the authentic captioned workflow proof in the required order', function (): void {
    $root = dirname(__DIR__, 2) . '/docs/videos/workflow';
    $manifest = workflowProofJson($root . '/manifest.json');
    $video = $manifest['video'] ?? null;
    $captionsPath = $manifest['captions'] ?? null;
    $auditPath = data_get($manifest, 'approvals.automated_audit.report');
    $frames = $manifest['frames'] ?? null;
    throw_unless(is_string($video) && is_string($captionsPath) && is_string($auditPath) && is_array($frames), RuntimeException::class, 'Expected workflow video manifest paths.');

    $audit = workflowProofJson($root . '/' . $auditPath);

    expect($manifest)
        ->toMatchArray([
            'schema_version' => 4,
            'duration_seconds' => 20,
            'resolution' => '1920x1080',
            'output_fps' => 30,
            'authentic_capture' => true,
            'generated_ui' => false,
            'generated_composition' => true,
            'burned_captions' => true,
            'has_audio' => true,
            'voiceover_only' => true,
            'no_music_or_sound_effects' => true,
            'public_safe' => true,
            'steps' => ['draft', 'review', 'schedule', 'publish', 'rollback'],
        ])
        ->and(is_file($root . '/' . $video))->toBeTrue()
        ->and(filesize($root . '/' . $video))->toBeGreaterThan(100_000)
        ->and(hash_file('sha256', $root . '/' . $video))->toBe($manifest['video_sha256'])
        ->and(is_file($root . '/' . $captionsPath))->toBeTrue()
        ->and(hash_file('sha256', $root . '/' . $captionsPath))->toBe($manifest['captions_sha256'])
        ->and(data_get($manifest, 'qa.black_frames'))->toBe(data_get($audit, 'checks.black_frame_scan.intervals'))
        ->and(data_get($manifest, 'qa.sensitive_identifiers_masked'))->toBeTrue()
        ->and(data_get($manifest, 'qa.unsafe_schedule_capture_replaced'))->toBeTrue()
        ->and(data_get($manifest, 'provenance.renderer.sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(data_get($manifest, 'approvals.automated_audit.status'))->toBe('approved')
        ->and(hash_file('sha256', $root . '/' . $auditPath))->toBe(data_get($manifest, 'approvals.automated_audit.report_sha256'))
        ->and(data_get($audit, 'result'))->toBeIn(['approved', 'approved_with_observation'])
        ->and(data_get($manifest, 'approvals.visual_review.status'))->toBeIn(['approved', 'pending'])
        ->and(data_get($manifest, 'approvals.privacy_review.status'))->toBeIn(['approved', 'pending'])
        ->and($manifest['privacy_corrections'])->toHaveCount(3);

    // Human approvals are bound to the exact media: a changed video must be re-reviewed.
    foreach (['visual_review', 'privacy_review'] as $review) {
        expect(data_get($manifest, "approvals.{$review}.media_sha256"))->toBe($manifest['video_sha256']);

        if (data_get($manifest, "approvals.{$review}.status") === 'approved') {
            expect(data_get($manifest, "approvals.{$review}.reviewer"))->toBeString()->not->toBe('')
                ->and(data_get($manifest, "approvals.{$review}.reviewed_at"))->toBeString();
        }
    }

    foreach ($frames as $frame) {
        expect(is_file($root . '/' . (is_string($frame) ? $frame : '')))->toBeTrue();
    }

    $captionedFrames = data_get($manifest, 'captioned_frames', []);
    throw_unless(is_array($captionedFrames), RuntimeException::class, 'Expected captioned workflow frames.');

    foreach ($captionedFrames as $frame) {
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

it('ships the workflow proof with a documented voiceover and no music or effects', function (): void {
    $root = dirname(__DIR__, 2) . '/docs/videos/workflow';
    $manifest = workflowProofJson($root . '/manifest.json');
    $audit = workflowProofJson($root . '/automated-audit.json');
    $video = workflowProofContents($root . '/publishing-workflow.mp4');
    $scenes = data_get($manifest, 'narration.scenes');
    throw_unless(is_array($scenes), RuntimeException::class, 'Expected narration scenes.');

    // The MP4 carries an audio track: a sound ('soun') handler besides the video one.
    expect($video)->toContain('soun')
        ->and(substr_count($video, 'hdlr'))->toBeGreaterThanOrEqual(2)
        ->and(data_get($audit, 'checks.audio_stream'))->toMatchArray([
            'status' => 'passed',
            'stream_count' => 1,
            'codec' => 'aac',
            'sample_rate' => '48000',
            'channels' => 2,
        ])
        ->and(data_get($audit, 'checks.loudness.status'))->toBe('passed')
        ->and(data_get($audit, 'checks.loudness.integrated_lufs'))->toBeGreaterThanOrEqual(-19)->toBeLessThanOrEqual(-13)
        ->and(data_get($audit, 'checks.loudness.true_peak_dbfs'))->toBeLessThanOrEqual(-0.5)
        ->and(data_get($audit, ['artifacts', 'publishing-workflow.mp4']))->toBe($manifest['video_sha256'])
        ->and($manifest['audio'])->toMatchArray(['codec' => 'aac', 'sample_rate' => 48000, 'channels' => 2])
        ->and($manifest['narration'])->toMatchArray(['provider' => 'ElevenLabs'])
        ->and(data_get($manifest, 'narration.model_id'))->toBeString()->not->toBe('')
        ->and(data_get($manifest, 'narration.voice_id'))->toBeString()->not->toBe('')
        ->and(data_get($manifest, 'narration.text_sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(data_get($manifest, 'narration.track_sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(data_get($manifest, 'narration.source_audio_sha256'))->toMatch('/^[a-f0-9]{64}$/')
        ->and(array_column($scenes, 'step'))->toBe($manifest['steps']);

    foreach ($scenes as $index => $scene) {
        // Each sentence starts inside its own four-second cue window and is short enough to finish in it.
        $start = data_get($scene, 'starts_at_seconds');
        $text = data_get($scene, 'text');
        throw_unless(is_string($text), RuntimeException::class, 'Expected narration text.');

        expect($start)->toBeGreaterThanOrEqual($index * 4)->toBeLessThan(($index * 4) + 1)
            ->and(str_word_count($text))->toBeBetween(6, 12);
    }

    expect(data_get($manifest, 'narration.text_sha256'))
        ->toBe(hash('sha256', implode("\n", array_column($scenes, 'text'))));

    // The manifest documents the voice, never the credential used to generate it.
    expect(json_encode($manifest, JSON_THROW_ON_ERROR))->not->toMatch('/xi-api-key|ELEVENLABS_API_KEY|sk_[a-f0-9]{16,}/i');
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

    $object = [];

    foreach ($decoded as $key => $value) {
        if (! is_string($key)) {
            throw new RuntimeException("Expected workflow proof JSON object at {$path}.");
        }

        $object[$key] = $value;
    }

    return $object;
}
