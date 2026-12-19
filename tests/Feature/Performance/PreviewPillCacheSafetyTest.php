<?php

declare(strict_types=1);

use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\Frontend\Data\Performance\ExtensionRenderContributionData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\RenderHooks\WorkspacePreviewPillHook;
use Illuminate\Http\Request;

/** @return list<ExtensionRenderContributionData> */
function publishingStudioBlockingContributions(): array
{
    return array_values(array_filter(
        resolve(RecordExtensionRenderContributionAction::class)->recorded(),
        fn (ExtensionRenderContributionData $record): bool => $record->packageName === 'capell-app/publishing-studio'
            && (! $record->cacheable || $record->sensitiveOutput),
    ));
}

it('keeps an anonymous public page cacheable with Publishing Studio installed', function (): void {
    app()->instance('request', Request::create('https://example.test/about', 'GET'));
    resolve(RecordExtensionRenderContributionAction::class)->clear();

    $html = resolve(RenderHookRegistry::class)->renderAll(RenderHookLocation::BodyEnd);
    $recorded = collect(resolve(RecordExtensionRenderContributionAction::class)->recorded())
        ->filter(fn (ExtensionRenderContributionData $record): bool => $record->contributionClass === WorkspacePreviewPillHook::class);

    expect($recorded)->not->toBeEmpty()
        ->and($html)->not->toContain('data-workspace-preview')
        ->and(publishingStudioBlockingContributions())->toBe([]);
});

it('shows the pill to a previewer and keeps that response out of the cache', function (): void {
    $workspace = Workspace::factory()->create(['name' => 'Spring launch']);
    $request = Request::create('https://example.test/about', 'GET');
    $request->attributes->set(ResolveWorkspaceContext::REQUEST_ATTRIBUTE, $workspace);
    app()->instance('request', $request);
    config(['capell.disable_cache' => true]);
    resolve(RecordExtensionRenderContributionAction::class)->clear();

    $html = resolve(RenderHookRegistry::class)->renderAll(RenderHookLocation::BodyEnd);

    expect($html)->toContain('data-workspace-preview')
        ->toContain('Spring launch')
        ->and(publishingStudioBlockingContributions())->not->toBe([]);
});
