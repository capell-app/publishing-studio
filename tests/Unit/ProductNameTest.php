<?php

declare(strict_types=1);

it('names the admin page and navigation after the manifest display name', function (): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $displayName = is_array($manifest) ? ($manifest['displayName'] ?? null) : null;

    expect($displayName)->toBe('Publishing Studio')
        ->and(__('capell-publishing-studio::workflow.title'))->toBe($displayName)
        ->and(__('capell-publishing-studio::workflow.navigation.label'))->toBe($displayName)
        ->and(__('capell-publishing-studio::workflow.owner'))->toBe($displayName);
});

it('does not name the product in the manifest captions with the retired page title', function (): void {
    $manifest = (string) file_get_contents(dirname(__DIR__, 2) . '/capell.json');

    expect($manifest)->not->toContain('Publishing Workflow');
});
