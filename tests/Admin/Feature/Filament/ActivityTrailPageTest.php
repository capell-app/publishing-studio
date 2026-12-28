<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Filament\Pages\ActivityTrailPage;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Activitylog\Models\Activity;

uses(CreatesAdminUser::class);

describe('ActivityTrailPage', function (): void {
    it('shows the shared one-sentence empty state when no supported activity exists', function (): void {
        test()->actingAsAdmin();
        Activity::query()->delete();

        $component = Livewire::test(ActivityTrailPage::class)
            ->assertOk()
            ->assertCountTableRecords(0)
            ->assertSeeText('No recent activity found');

        $page = $component->instance();
        throw_unless($page instanceof ActivityTrailPage, RuntimeException::class, 'Expected the ActivityTrailPage component.');

        expect($page->getTable()->getEmptyStateDescription())->toBeNull();
    });

    it('can access the activity trail page', function (): void {
        test()->actingAsAdmin();

        get(ActivityTrailPage::getUrl())
            ->assertSuccessful();
    });

    it('displays recent supported activity records in the table', function (): void {
        test()->actingAsAdmin();

        $page = Page::factory()->create();
        Activity::query()->delete();
        $activity = activity()->causedBy(auth()->user())->performedOn($page)->event('created')->log('created');

        Livewire::test(ActivityTrailPage::class)
            ->assertOk()
            ->assertCountTableRecords(1)
            ->assertCanSeeTableRecords([$activity])
            ->assertSeeText('Activity Trail')
            ->assertDontSeeText('No recent activity found');
    });

    it('shows the empty state when all recorded activity is excluded', function (): void {
        test()->actingAsAdmin();
        $user = User::factory()->create();
        $page = Page::factory()->create();
        Activity::query()->delete();

        $oldActivity = activity()->performedOn($page)->event('created')->createdAt(now()->subDays(31))->log('created');
        $unsupportedSubject = activity()->performedOn($user)->event('created')->log('created');
        $unsupportedEvent = activity()->performedOn($page)->event('viewed')->log('viewed');

        expect(Activity::query()->count())->toBe(3);

        Livewire::test(ActivityTrailPage::class)
            ->assertOk()
            ->assertCountTableRecords(0)
            ->assertCanNotSeeTableRecords([$oldActivity, $unsupportedSubject, $unsupportedEvent])
            ->assertSeeText('No recent activity found');
    });

    it('shows the newest activity first and turns round when sorted by time', function (): void {
        test()->actingAsAdmin();
        $page = Page::factory()->create();
        Activity::query()->delete();
        $older = activity()->causedBy(auth()->user())->performedOn($page)->event('created')->createdAt(now()->subDays(2))->log('created');
        $newer = activity()->causedBy(auth()->user())->performedOn($page)->event('updated')->createdAt(now()->subDay())->log('updated');

        $list = Livewire::test(ActivityTrailPage::class)
            ->assertCanSeeTableRecords([$newer, $older], inOrder: true)
            ->sortTable('created_at')
            ->assertCanSeeTableRecords([$older, $newer], inOrder: true)
            ->instance();
        throw_unless($list instanceof ActivityTrailPage, RuntimeException::class, 'Expected the ActivityTrailPage component.');

        // The person is found through whichever kind of account acted, which a list cannot sort by.
        expect($list->getTable()->getColumn('causer.name')?->isSortable())->toBeFalse();
    });

    it('denies access to unauthorized users', function (): void {
        test()->actingAsUser();

        get(ActivityTrailPage::getUrl())
            ->assertForbidden();
    });
});
