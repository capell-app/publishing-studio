<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Filament\Widgets\ContentSchedulerOverviewFilamentWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('renders scheduler event counts', function (): void {
    Page::factory()->create([
        'name' => 'Launch page',
        'visible_from' => now()->addDay(),
        'visible_until' => now()->addDays(10),
    ]);
    Workspace::factory()->scheduled(now()->addDays(2))->create([
        'name' => 'Launch workspace',
        'embargo_until' => now()->addDay(),
        'review_reminder_at' => now()->addHours(6),
    ]);

    Page::factory()->create([
        'name' => 'Autumn page',
        'visible_from' => now()->addDays(3),
    ]);

    $widget = new RenderedDocument(livewire(ContentSchedulerOverviewFilamentWidget::class)->assertOk()->html());
    $texts = static fn (string $part): array => array_map(
        static fn (DOMElement $element): string => trim($element->textContent),
        $widget->elements('//*[contains(concat(" ", normalize-space(@class), " "), " fi-wi-stats-overview-stat-' . $part . ' ")]'),
    );

    // Two pages and one release go live, one page is taken down.
    expect(array_combine($texts('label'), $texts('value')))->toBe([
        'Publish' => '3',
        'Unpublish' => '1',
        'Embargo' => '1',
        'Review Reminder' => '1',
        'Failed' => '0',
        'Blocked' => '0',
    ]);
});
