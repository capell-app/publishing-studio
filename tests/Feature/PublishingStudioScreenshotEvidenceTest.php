<?php

declare(strict_types=1);

it('promotes only truthful live Publishing Studio evidence', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    /** @var array<string, mixed> $manifest */
    $manifest = json_decode(
        (string) file_get_contents($packageRoot . '/capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    /** @var array<string, mixed> $contract */
    $contract = json_decode(
        (string) file_get_contents($packageRoot . '/docs/screenshots.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($manifest)->toBeArray()
        ->and($contract)->toBeArray();

    $requiredEvidenceIds = [];
    $entries = $contract['entries'] ?? null;

    throw_unless(is_array($entries), RuntimeException::class, 'Expected screenshot contract entries.');

    foreach ($entries as $entry) {
        if (is_array($entry) && ($entry['required'] ?? true) === true) {
            $requiredEvidenceIds[] = $entry['id'] ?? null;
        }
    }

    $marketplacePaths = [];
    $marketplace = $manifest['marketplace'] ?? null;
    $screenshots = is_array($marketplace) ? ($marketplace['screenshots'] ?? null) : null;

    throw_unless(is_array($screenshots), RuntimeException::class, 'Expected Marketplace screenshots.');

    foreach ($screenshots as $screenshot) {
        if (is_array($screenshot)) {
            $marketplacePaths[] = $screenshot['path'] ?? null;
        }
    }

    expect($requiredEvidenceIds)->toBe([
        'editorial-timeline-dashboard',
        'editor-responsibility',
        'live-preview',
        'preview-link-management',
        'compare-readiness',
        'approval-history',
        'scheduled-publishing',
        'stale-drafts',
        'activity-history',
        'rollback-restore',
        'publishing-studio-close-up',
    ])
        ->and($marketplacePaths)->toBe([
            'docs/screenshots/publishing-studio-close-up.webp',
            'docs/assets/marketplace/extension-card.jpg',
            'docs/screenshots/editor-responsibility.png',
            'docs/screenshots/editorial-timeline-dashboard.png',
            'docs/screenshots/live-preview.png',
            'docs/screenshots/preview-link-management.png',
            'docs/screenshots/scheduled-publishing.png',
            'docs/screenshots/stale-drafts.png',
        ]);
});
