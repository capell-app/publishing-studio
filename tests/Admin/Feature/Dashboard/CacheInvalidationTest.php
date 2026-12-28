<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget as WorkspaceMergeHistoryWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Cache::flush();
});

it('invalidates workspace merge history cache when replicating a page', function (): void {
    $page = Page::factory()->create();

    // Cache workspace merge history
    $widget = new WorkspaceMergeHistoryWidget;
    $cachedData = $widget->data();
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeTrue();

    // Replicate should clear cache
    ReplicatePageAction::run($page);

    // Verify cache was invalidated
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeFalse();
});

it('invalidates workspace merge history cache when saving a page', function (): void {
    $page = Page::factory()->create();

    // Cache workspace merge history
    $widget = new WorkspaceMergeHistoryWidget;
    $cachedData = $widget->data();
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeTrue();

    // Save should clear cache
    PageSavedAction::run($page);

    // Verify cache was invalidated
    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeFalse();
});

it('leaves the merge history cache alone until the page is committed', function (): void {
    $page = Page::factory()->create();
    new WorkspaceMergeHistoryWidget()->data();

    DB::transaction(static function () use ($page): void {
        PageSavedAction::run($page);
        expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeTrue();
    });

    expect(Cache::has('dashboard:workspace-merge-history-entries'))->toBeFalse();
});
