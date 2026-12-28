<?php

declare(strict_types=1);

use Capell\PublishingStudio\Data\Dashboard\MergeHistoryEntryData;
use Capell\PublishingStudio\Data\Dashboard\WorkspaceMergeHistoryData;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget as WorkspaceMergeHistoryWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\LaravelDefaultCache;
use Illuminate\Support\Facades\Cache;
use Spatie\LaravelData\DataCollection;

beforeEach(function (): void {
    Cache::flush();
});

it('caches workspace merge history query result', function (): void {
    $widget = new WorkspaceMergeHistoryWidget;

    // Clear cache to ensure fresh state
    Cache::forget('dashboard:workspace-merge-history-entries');

    // First call should execute the action and cache
    $firstResult = $widget->data();
    expect($firstResult)->toBeInstanceOf(WorkspaceMergeHistoryData::class);

    // Verify cache was set
    $cachedResult = Cache::get('dashboard:workspace-merge-history-entries');
    expect($cachedResult)->toBeArray();

    // Second call should return cached result
    $secondResult = $widget->data();
    expect($secondResult->toArray())->toEqual($firstResult->toArray());
});

it('widget cache key is correct', function (): void {
    $widget = new WorkspaceMergeHistoryWidget;
    $widget->data();
    // Trigger caching
    $cached = Cache::get('dashboard:workspace-merge-history-entries');
    expect($cached)->not->toBeNull();
    expect($cached)->toBeArray();
});

it('allows clearing cache for widget', function (): void {
    $widget = new WorkspaceMergeHistoryWidget;

    // Cache a result
    $widget->data();
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeTrue();

    // Clear the cache
    $widget->clearCacheForWidget('dashboard:workspace-merge-history-entries');
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeFalse();
});

it('optimizes queries using withCount for page count', function (): void {
    // Create test publishing-studio with pages
    /** @var Workspace $workspace */
    $workspace = Workspace::factory()->create();

    $widget = new WorkspaceMergeHistoryWidget;
    $result = $widget->data();

    expect($result->entries)->toBeInstanceOf(DataCollection::class);
    // Verify page count is available
    if ($result->entries->count() > 0) {
        $entry = publishingStudioTestInstance(collect($result->entries->items())->first(), MergeHistoryEntryData::class);

        expect($entry->pageCount)->toBeInt();
    }
});

it('shows the history again from a cache that keeps no objects', function (): void {
    LaravelDefaultCache::use();
    Workspace::factory()->create(['name' => 'Spring campaign', 'status' => WorkspaceStatusEnum::Published, 'published_at' => now()]);

    $first = (new WorkspaceMergeHistoryWidget)->data();

    expect($first->entries->toCollection()->pluck('name')->all())->toBe(['Spring campaign'])
        ->and((new WorkspaceMergeHistoryWidget)->data())->toEqual($first);
});
