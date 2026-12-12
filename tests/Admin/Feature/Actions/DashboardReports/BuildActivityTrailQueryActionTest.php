<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\DashboardReports\BuildActivityTrailQueryAction;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->actingAs($this->createUserWithRole('super_admin'));
});

describe('BuildActivityTrailQueryAction', function (): void {
    it('returns activity records for editorial models only', function (): void {
        // Arrange — create models without triggering auto-logging via the LogsActivity trait
        $page = activity()->withoutLogs(fn (): Page => Page::factory()->create());
        $site = activity()->withoutLogs(fn (): Site => Site::factory()->create());

        // Create activity logs for editorial models with explicit event values
        activity()->causedBy(auth()->user())->performedOn($page)->event('created')->log('created');
        activity()->causedBy(auth()->user())->performedOn($site)->event('updated')->log('updated');

        // Act
        $query = BuildActivityTrailQueryAction::run();
        $activities = $query->get();

        // Assert — morph map stores aliases, not full class names
        expect($activities)->toHaveCount(2);
        expect($activities->pluck('subject_type')->unique())->toContain(
            (new Page)->getMorphClass(),
            (new Site)->getMorphClass(),
        );
    });

    it('filters by last 30 days by default', function (): void {
        // Arrange
        $page = activity()->withoutLogs(fn (): Page => Page::factory()->create());
        activity()->causedBy(auth()->user())->performedOn($page)->event('created')->log('created');

        // Create an old activity record (>30 days)
        activity()->performedOn($page)->event('created')->log('old-event');
        Activity::query()
            ->where('description', 'old-event')
            ->firstOrFail()
            ->forceFill(['created_at' => now()->subDays(31)])
            ->saveQuietly();

        // Act
        $query = BuildActivityTrailQueryAction::run();
        $activities = $query->get();

        // Assert - should only have the recent one
        expect($activities)->toHaveCount(1);
    });

    it('excludes system events', function (): void {
        // Arrange — create page without auto-logging to control the event set precisely
        $page = activity()->withoutLogs(fn (): Page => Page::factory()->create());

        // Create editorial events with explicit event values
        activity()->causedBy(auth()->user())->performedOn($page)->event('created')->log('created');
        activity()->causedBy(auth()->user())->performedOn($page)->event('updated')->log('updated');

        // Create a system event (not in the allowed list)
        activity()->causedBy(auth()->user())->performedOn($page)->event('viewed')->log('viewed');

        // Act
        $query = BuildActivityTrailQueryAction::run();
        $activities = $query->get();

        // Assert - should only have created and updated
        expect($activities)->toHaveCount(2);
        expect($activities->pluck('event')->unique())->toContain('created', 'updated')
            ->and($activities->pluck('event'))->not->toContain('viewed');
    });

    it('keeps activity for hard-deleted subjects visible to global actors', function (): void {
        activity()->disableLogging();
        $page = Page::factory()->create();
        activity()->enableLogging();
        activity()->causedBy(auth()->user())->performedOn($page)->event('deleted')->log('deleted');
        activity()->disableLogging();
        $page->forceDelete();
        activity()->enableLogging();

        $events = (new BuildActivityTrailQueryAction)->handle()->get()->pluck('event')->all();

        expect($events)->toContain('deleted');
    });

    it('scopes editorial activity to the current actors visible sites', function (): void {
        $firstSite = Site::factory()->create();
        $secondSite = Site::factory()->create();
        Role::findOrCreate('administrator', 'web');
        $siteActor = $this->createUserWithRole('administrator');
        DB::table('model_has_roles')
            ->where('model_type', $siteActor->getMorphClass())
            ->where('model_id', $siteActor->getKey())
            ->update(['team_id' => $firstSite->getKey()]);
        $siteActor->unsetRelation('roles');
        $superAdmin = $this->createUserWithRole('super_admin');

        $firstWorkspace = Workspace::factory()->create();
        $secondWorkspace = Workspace::factory()->create();
        $firstPage = Page::factory()->create([
            'site_id' => $firstSite->getKey(),
            'workspace_id' => $firstWorkspace->getKey(),
        ]);
        $secondPage = Page::factory()->create([
            'site_id' => $secondSite->getKey(),
            'workspace_id' => $secondWorkspace->getKey(),
        ]);

        Activity::query()->delete();

        $recordActivity = static function (Model $subject, string $description): void {
            Activity::query()->create([
                'log_name' => 'default',
                'description' => $description,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'event' => 'updated',
            ]);
        };

        $recordActivity($firstPage, 'first-page');
        $recordActivity($firstSite, 'first-site');
        $recordActivity($firstWorkspace, 'first-workspace');
        $recordActivity($secondPage, 'second-page');
        $recordActivity($secondSite, 'second-site');
        $recordActivity($secondWorkspace, 'second-workspace');

        $this->actingAs($siteActor);

        expect(resolve(BuildActivityTrailQueryAction::class)->handle()->pluck('description')->all())
            ->toEqualCanonicalizing(['first-page', 'first-site', 'first-workspace']);

        $this->actingAs($superAdmin);

        expect(resolve(BuildActivityTrailQueryAction::class)->handle()->pluck('description')->all())
            ->toEqualCanonicalizing([
                'first-page',
                'first-site',
                'first-workspace',
                'second-page',
                'second-site',
                'second-workspace',
            ]);
    });
});
