<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\ExecuteSchedulerEventAction;
use Capell\PublishingStudio\Actions\ListPublishingRevisionsAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Approvals\RecordReviewDecisionAction;
use Capell\PublishingStudio\Enums\ReviewDecisionEnum;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\WorkspaceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

it('recovers a reviewed scheduled Page release with the complete installed registry and preserves unrelated content', function (): void {
    $this->actingAsAdmin();
    $actor = auth()->user();
    throw_unless($actor instanceof User, RuntimeException::class);
    $registered = WorkspaceRegistry::modelClasses();
    expect($registered)->toContain(Page::class, PageUrl::class, Translation::class);
    expect(config('capell.publishing-studio.publish_checks'))->not->toBeEmpty();
    Notification::fake();
    $previousClock = CarbonImmutable::getTestNow();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-19 09:00:00', 'UTC'));

    try {
        $site = SiteDomain::factory()->default()->create()->site;
        $foreign = Page::factory()->site($site)->withTranslations(data: ['title' => 'Unrelated studio journal', 'content' => '<p>Keep this journal unchanged.</p>'])->create(['name' => 'Unrelated studio journal']);
        $page = Page::factory()->site($site)->withTranslations(data: ['title' => 'Studio release notes', 'content' => '<p>Known-good studio release copy.</p>'])->create(['name' => 'Studio release notes']);
        $approve = static function (Workspace $workspace) use ($actor): Workspace {
            $assignment = WorkspaceReviewAssignment::query()->create([
                'workspace_id' => $workspace->getKey(),
                'reviewer_type' => $actor->getMorphClass(),
                'reviewer_id' => $actor->getKey(),
                'required_for' => 'publish',
            ]);
            $workspace->submitForApproval($actor, 'Ready for editorial review.');

            return RecordReviewDecisionAction::run($assignment, ReviewDecisionEnum::Approved, $actor, 'Reviewed and approved for the studio release.');
        };
        $baselineDraft = SaveRecordDraftAction::run($page, ['name' => 'Studio release baseline'], $actor);
        $baseline = resolve(Publisher::class)->publish($approve($baselineDraft->workspace), $actor, 'Known-good studio release');
        expect(array_keys($baseline->manifest))->toBe($registered);
        $foreign->refresh()->load(['translations', 'pageUrls']);
        $foreignAttributes = $foreign->getAttributes();
        $foreignTranslations = $foreign->translations->map->getAttributes()->all();
        $foreignUrls = $foreign->pageUrls->map->getAttributes()->all();
        $siteAttributes = $site->refresh()->getAttributes();
        $baselinePage = Page::query()->where('uuid', $page->uuid)->sole();
        $releaseDraft = SaveRecordDraftAction::run($baselinePage, ['name' => 'Studio scheduled release'], $actor);
        $approved = $approve($releaseDraft->workspace);
        $scheduledFor = CarbonImmutable::now()->addMinute();
        (new SchedulePublishAction)->schedule($approved, $scheduledFor, $actor, 'Publish after the recorded editorial review.');
        $event = SchedulerEvent::query()->where('workspace_id', $approved->getKey())->where('event_type', SchedulerEventTypeEnum::Publish->value)->sole();
        CarbonImmutable::setTestNow($scheduledFor->addSecond());
        ExecuteSchedulerEventAction::run($event);
        expect($event->fresh()?->state)->toBe(SchedulerEventStateEnum::Executed)
            ->and(Version::currentLive()?->source_workspace_id)->toBe($approved->getKey())
            ->and(Page::query()->where('uuid', $page->uuid)->sole()->name)->toBe('Studio scheduled release');
        $revision = ListPublishingRevisionsAction::run($baselinePage)->firstWhere('version_id', $baseline->getKey());
        expect($revision)->toBeInstanceOf(PublishingRevision::class);
        throw_unless($revision instanceof PublishingRevision, RuntimeException::class);
        $recovery = RollbackPublishingReleaseAction::run($revision, $actor, 'Recover the reviewed known-good studio release.');
        expect(Version::currentLive()?->getKey())->toBe($baseline->getKey())
            ->and($recovery->rollback_of_version_id)->toBe($baseline->getKey())
            ->and($recovery->notes)->toBe('Recover the reviewed known-good studio release.')
            ->and(Page::query()->where('uuid', $page->uuid)->sole()->name)->toBe('Studio release baseline')
            ->and(WorkspaceRegistry::modelClasses())->toBe($registered)
            ->and($foreign->fresh()?->getAttributes())->toBe($foreignAttributes)
            ->and($foreign->fresh()?->translations->map->getAttributes()->all())->toBe($foreignTranslations)
            ->and($foreign->fresh()?->pageUrls->map->getAttributes()->all())->toBe($foreignUrls)
            ->and($site->fresh()?->getAttributes())->toBe($siteAttributes);
        foreach ($registered as $modelClass) {
            $expectedIds = $baseline->manifestIdsFor($modelClass);
            sort($expectedIds);
            $model = new $modelClass;
            $query = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0);
            if (Schema::hasColumn($model->getTable(), 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            $actualIds = $query->orderBy($model->getKeyName())->pluck($model->getKeyName())->map(static function (mixed $id): int {
                throw_unless(is_int($id), RuntimeException::class, 'Expected an integer draftable record identifier.');

                return $id;
            })->all();
            expect($actualIds)->toBe($expectedIds);
        }
    } finally {
        CarbonImmutable::setTestNow($previousClock);
    }
});
