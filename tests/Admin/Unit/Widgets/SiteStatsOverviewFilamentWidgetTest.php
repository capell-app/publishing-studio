<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\SiteStatsDataProvider;
use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Dashboard\BuildSiteStatsAction;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceSiteStatsDataProvider;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

it('counts the releases of the chosen period, those still to come, and the live pages', function (string $period, int $published): void {
    $this->travelTo(CarbonImmutable::parse('2026-07-15 12:00:00', 'UTC'));
    $this->actingAsAdmin();
    Page::factory()->createOne(['workspace_id' => Workspace::factory()->open()->create()->getKey()]);
    Page::factory()->createOne(['workspace_id' => Workspace::factory()->scheduled(now()->addDays(2))->create()->getKey()]);

    foreach (['2026-07-15 09:00:00', '2026-07-14 09:00:00', '2026-07-03 09:00:00', '2026-02-01 09:00:00', '2025-03-01 09:00:00'] as $index => $moment) {
        Version::query()->create([
            'uuid' => (string) Str::uuid(),
            'number' => $index + 1,
            'name' => 'Release ' . ($index + 1),
            'is_live' => false,
            'manifest' => [],
            'published_at' => $moment,
        ]);
        Page::factory()->createOne(['visible_from' => $moment]);
    }

    $data = BuildSiteStatsAction::run($period);

    expect($data->publishedCount)->toBe($published)
        ->and(array_sum($data->sparklinePublished))->toBe($published)
        ->and($data->pendingCount)->toBe(1)
        ->and($data->totalPagesCount)->toBe(5);
})->with([
    'today' => ['today', 1],
    'this week' => ['this_week', 2],
    'this month' => ['this_month', 3],
    'this year' => ['this_year', 4],
]);

it('binds workspace stats to the admin dashboard stats provider contract', function (): void {
    expect(app()->get(SiteStatsDataProvider::class))
        ->toBeInstanceOf(WorkspaceSiteStatsDataProvider::class);
});

it('returns 7-point sparklines', function (): void {
    $data = BuildSiteStatsAction::run('last_30_days');
    expect($data->sparklinePublished)->toHaveCount(7);
});

it('is hidden when unauthenticated', function (): void {
    expect(SiteStatsOverviewFilamentWidget::canView())->toBeFalse();
});

it('is visible when authenticated', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    expect(SiteStatsOverviewFilamentWidget::canView())->toBeTrue();
});

it('is hidden when settings key is disabled', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $settings = resolve(AdminSettings::class);
    $settings->enabled_widgets = ['site_stats_overview' => false];
    $settings->save();

    expect(SiteStatsOverviewFilamentWidget::canView())->toBeFalse();
});
