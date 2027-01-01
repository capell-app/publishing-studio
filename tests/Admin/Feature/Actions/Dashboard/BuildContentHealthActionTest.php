<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\ContentHealthDataProvider;
use Capell\Admin\Data\Dashboard\ContentHealthIssueData;
use Capell\Core\Enums\TranslatableType;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\Dashboard\BuildContentHealthAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceContentHealthDataProvider;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('binds workspace content health to the admin dashboard content health provider contract', function (): void {
    expect(app()->get(ContentHealthDataProvider::class))
        ->toBeInstanceOf(WorkspaceContentHealthDataProvider::class);
});

it('counts pages with missing meta description', function (): void {
    // 3 pages with empty/missing meta description
    $missingPages = Page::factory()->count(3)->create(['visible_from' => now()->subYear()]);
    foreach ($missingPages as $page) {
        Translation::factory()->create([
            'translatable_type' => TranslatableType::Page->value,
            'translatable_id' => $page->id,
            'meta' => ['description' => ''],
        ]);
    }

    // 2 pages with populated meta description
    $populatedPages = Page::factory()->count(2)->create(['visible_from' => now()->subYear()]);
    foreach ($populatedPages as $page) {
        Translation::factory()->create([
            'translatable_type' => TranslatableType::Page->value,
            'translatable_id' => $page->id,
            'meta' => ['description' => 'Some description'],
        ]);
    }

    $result = BuildContentHealthAction::run();
    $issue = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'missing_meta',
    );

    expect($issue->count)->toBe(3);
});

it('counts all pages sharing a duplicate title within the same site', function (): void {
    $language = Language::factory()->create();
    $siteA = Site::factory()->withTranslations()->create();
    $siteB = Site::factory()->withTranslations()->create();

    // 3 pages titled "About" in site A — all 3 are duplicates
    $pagesA = Page::factory()->count(3)->site($siteA)->create(['visible_from' => now()->subYear()]);
    foreach ($pagesA as $page) {
        Translation::factory()->slug('about-' . $page->id)->create([
            'translatable_type' => TranslatableType::Page->value,
            'translatable_id' => $page->id,
            'title' => 'About',
            'language_id' => $language->id,
        ]);
    }

    // 1 page titled "About" in site B — unique within that site, not a duplicate
    $pageB = Page::factory()->site($siteB)->create(['visible_from' => now()->subYear()]);
    Translation::factory()->slug('about-' . $pageB->id)->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $pageB->id,
        'title' => 'About',
        'language_id' => $language->id,
    ]);

    $result = BuildContentHealthAction::run();
    $issue = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'duplicate_titles',
    );

    // Only the 3 site A pages are in a duplicate group
    expect($issue->count)->toBe(3);
});

it('only counts duplicates within the same site', function (): void {
    $language = Language::factory()->create();
    $siteA = Site::factory()->withTranslations()->create();
    $siteB = Site::factory()->withTranslations()->create();

    // 1 page "About" in each site — not duplicates of each other
    $pageA = Page::factory()->site($siteA)->create(['visible_from' => now()->subYear()]);
    Translation::factory()->slug('about-' . $pageA->id)->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $pageA->id,
        'title' => 'About',
        'language_id' => $language->id,
    ]);

    $pageB = Page::factory()->site($siteB)->create(['visible_from' => now()->subYear()]);
    Translation::factory()->slug('about-' . $pageB->id)->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $pageB->id,
        'title' => 'About',
        'language_id' => $language->id,
    ]);

    $result = BuildContentHealthAction::run();
    $issue = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'duplicate_titles',
    );

    expect($issue->count)->toBe(0);
});

it('counts stale pages older than the threshold', function (): void {
    // 2 pages updated 100 days ago — stale
    Page::factory()->count(2)->create([
        'visible_from' => now()->subYear(),
        'updated_at' => now()->subDays(100),
    ]);

    // 1 page updated 30 days ago — not stale
    Page::factory()->create([
        'visible_from' => now()->subYear(),
        'updated_at' => now()->subDays(30),
    ]);

    $result = BuildContentHealthAction::run(staleDays: 90);
    $issue = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'stale',
    );

    expect($issue->count)->toBe(2);
});

it('excludes draft workspace pages from every count', function (): void {
    $draft = Workspace::factory()->open()->create();

    $draftPage = Page::factory()->create(['workspace_id' => $draft->id]);
    Translation::factory()->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $draftPage->id,
        'meta' => ['description' => ''],
    ]);

    $result = BuildContentHealthAction::run();
    $missingMeta = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'missing_meta',
    );
    $stale = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'stale',
    );

    expect($missingMeta->count)->toBe(0)
        ->and($stale->count)->toBe(0);
});

it('filters by site when provided', function (): void {
    $siteA = Site::factory()->withTranslations()->create();
    $siteB = Site::factory()->withTranslations()->create();

    // Page in site A with missing meta
    $pageA = Page::factory()->site($siteA)->create([
        'visible_from' => now()->subYear(),
        'updated_at' => now()->subDays(100),
    ]);
    Translation::factory()->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $pageA->id,
        'meta' => ['description' => ''],
    ]);

    // Page in site B with missing meta
    $pageB = Page::factory()->site($siteB)->create([
        'visible_from' => now()->subYear(),
        'updated_at' => now()->subDays(100),
    ]);
    Translation::factory()->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $pageB->id,
        'meta' => ['description' => ''],
    ]);

    $result = BuildContentHealthAction::run(site: $siteA);
    $missingMeta = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'missing_meta',
    );
    $stale = $result->issues->toCollection()->firstOrFail(
        fn (ContentHealthIssueData $issue): bool => $issue->id === 'stale',
    );

    expect($missingMeta->count)->toBe(1)
        ->and($stale->count)->toBe(1);
});

it('looks for empty content in one language, and does not say that all is well when it did not look', function (): void {
    $language = Language::factory()->create();
    $page = Page::factory()->create(['visible_from' => now()->subYear()]);
    Translation::factory()->create([
        'translatable_type' => TranslatableType::Page->value,
        'translatable_id' => $page->id,
        'language_id' => $language->id,
        'content' => null,
    ]);

    expect(BuildContentHealthAction::run()->issues->toCollection()->pluck('id'))->not->toContain('empty_content')
        ->and(BuildContentHealthAction::run(language: $language)->issues->toCollection()->pluck('count', 'id')->get('empty_content'))->toBe(1);
});
