<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Contracts\EditorialCalendarEventContributor;
use Capell\PublishingStudio\Data\EditorialCalendarEventData;
use Capell\PublishingStudio\Data\EditorialCalendarQueryData;
use Capell\PublishingStudio\Filament\Widgets\ContentSchedulerCalendarFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('renders scheduled event dates in the content scheduler calendar', function (): void {
    Page::factory()->create([
        'name' => 'Calendar date fixture',
        'visible_from' => now()->addDays(3),
    ]);

    livewire(ContentSchedulerCalendarFilamentWidget::class)
        ->assertOk()
        ->assertSee('Calendar date fixture');
});

it('renders failure details for linked and unlinked calendar events', function (): void {
    app()->bind(
        'publishing-studio.tests.calendar-failure-contributor',
        fn (): EditorialCalendarEventContributor => new class implements EditorialCalendarEventContributor
        {
            public function editorialCalendarEvents(EditorialCalendarQueryData $query): iterable
            {
                return [
                    new EditorialCalendarEventData(
                        id: 'linked-event',
                        sourcePackage: 'capell-app/publishing-studio',
                        sourceType: 'page',
                        sourceId: '1',
                        title: 'Linked calendar event',
                        eventType: 'publish',
                        startsAt: CarbonImmutable::now()->addDays(3),
                        recordUrl: '/admin/pages/1',
                        metadata: ['failure' => 'Linked event failure'],
                    ),
                    new EditorialCalendarEventData(
                        id: 'unlinked-event',
                        sourcePackage: 'capell-app/publishing-studio',
                        sourceType: 'workspace',
                        sourceId: '2',
                        title: 'Unlinked calendar event',
                        eventType: 'publish',
                        startsAt: CarbonImmutable::now()->addDays(3),
                        metadata: ['failure' => 'Unlinked event failure'],
                    ),
                ];
            }
        },
    );
    app()->tag(['publishing-studio.tests.calendar-failure-contributor'], EditorialCalendarEventContributor::TAG);

    livewire(ContentSchedulerCalendarFilamentWidget::class)
        ->assertOk()
        ->assertSee('Linked event failure')
        ->assertSee('Unlinked event failure');
});
