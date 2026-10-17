<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Contracts\EditorialCalendarEventContributor;
use Capell\PublishingStudio\Data\EditorialCalendarEventData;
use Capell\PublishingStudio\Data\EditorialCalendarQueryData;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Widgets\ContentSchedulerCalendarFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Once;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

it('denies initial and lazy calendar reads without the scheduler page permission', function (bool $lazy): void {
    $this->actingAsUser();
    expect(ScheduledPublishingPage::canAccess())->toBeFalse();
    $component = Livewire::test(ContentSchedulerCalendarFilamentWidget::class, ['lazy' => $lazy]);
    if ($lazy) {
        $component->assertSuccessful();
        $placeholder = (new RenderedDocument($component->html()))->element('//*[@x-intersect]');
        $callback = $placeholder->getAttribute('x-intersect');
        throw_unless(preg_match("/__lazyLoad\\('([^']+)'\\)/", $callback, $matches) === 1, RuntimeException::class, 'Expected a lazy-load callback.');
        $component = $component->call('__lazyLoad', $matches[1]);
    }

    $component->assertForbidden();
    expect(ContentSchedulerCalendarFilamentWidget::canView())->toBeFalse();
})->with(['initial render' => false, 'lazy read' => true]);

it('denies direct calendar reads without the scheduler page permission', function (): void {
    $this->actingAsUser();

    try {
        (new ContentSchedulerCalendarFilamentWidget)->eventsByDate();
        $this->fail('Expected direct calendar access to be forbidden.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
});

it('uses the configured scheduler page permission', function (bool $allowed): void {
    FilamentShield::buildPermissionKeyUsing(
        static fn (string $entity): ?string => $entity === ScheduledPublishingPage::class ? 'custom-scheduler-access' : null,
    );
    Once::flush();
    $permission = $allowed ? 'custom-scheduler-access' : 'View:ScheduledPublishingPage';
    Permission::findOrCreate($permission, 'web');
    $this->actingAs($this->createUserWithPermission($permission));
    $permissions = FilamentShield::getPages()[ScheduledPublishingPage::class]['permissions'] ?? [];
    expect($permissions)->toHaveKey('custom-scheduler-access')
        ->and(ContentSchedulerCalendarFilamentWidget::canView())->toBe($allowed);
    $component = Livewire::test(ContentSchedulerCalendarFilamentWidget::class, ['lazy' => false]);
    if ($allowed) {
        $component->assertSuccessful();
    } else {
        $component->assertForbidden();
    }
})->with(['resolved grant' => true, 'obsolete default grant' => false]);

it('denies the calendar widget when its page has no registered permission', function (): void {
    config(['filament-shield.pages.exclude' => [ScheduledPublishingPage::class]]);
    Once::flush();
    expect(ContentSchedulerCalendarFilamentWidget::canView())->toBeFalse();
    Livewire::test(ContentSchedulerCalendarFilamentWidget::class, ['lazy' => false])->assertForbidden();
});
