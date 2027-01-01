<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\Dashboard\BuildRecentlyPublishedAction;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('stops at the number of pages that was asked for', function (): void {
    Page::factory()->count(4)->create(['visible_from' => now()->subDay()]);

    expect(BuildRecentlyPublishedAction::run(3)->items->count())->toBe(3);
});

it('lists the pages of one site, with the name of that site', function (): void {
    $site = Site::factory()->withTranslations()->create(['name' => 'Acme Corp']);
    $page = Page::factory()->site($site)->create(['visible_from' => now()->subDay()]);
    Page::factory()->site(Site::factory()->withTranslations()->create())->create(['visible_from' => now()->subDay()]);

    $items = BuildRecentlyPublishedAction::run(10, $site)->items->toCollection();

    expect($items->pluck('siteName', 'pageId')->all())->toBe([$page->id => 'Acme Corp']);
});
