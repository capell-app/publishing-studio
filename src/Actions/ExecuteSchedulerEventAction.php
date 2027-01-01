<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Data\PublishBlockerData;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\ScheduledPublishAuthorizationException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\ScheduledPublishConflictNotification;
use Capell\PublishingStudio\Publisher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class ExecuteSchedulerEventAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerEvent $event): void
    {
        if ($event->state === SchedulerEventStateEnum::Executed) {
            return;
        }

        $claimed = DB::transaction(function () use ($event): bool {
            $lockedEvent = SchedulerEvent::query()
                ->whereKey($event->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedEvent instanceof SchedulerEvent || ! $this->canClaim($lockedEvent)) {
                return false;
            }

            if ($lockedEvent->state === SchedulerEventStateEnum::Executing) {
                $lockedEvent->failure_count += 1;
                $lockedEvent->last_failed_at = CarbonImmutable::now();
                $lockedEvent->last_failure_class = 'stale_execution';
                $lockedEvent->last_failure_message = __('capell-publishing-studio::scheduler.failures.stale_execution');

                if ($lockedEvent->failure_count >= $lockedEvent->maximumAttempts()) {
                    $lockedEvent->state = SchedulerEventStateEnum::Failed;
                    $lockedEvent->claimed_at = null;
                    $lockedEvent->next_attempt_at = null;
                    $lockedEvent->save();
                    $event->setRawAttributes($lockedEvent->getAttributes(), true);

                    return false;
                }
            }

            $lockedEvent->state = SchedulerEventStateEnum::Executing;
            $lockedEvent->claimed_at = CarbonImmutable::now();
            $lockedEvent->last_attempted_at = CarbonImmutable::now();
            $lockedEvent->save();

            $event->setRawAttributes($lockedEvent->getAttributes(), true);

            return true;
        });

        if (! $claimed) {
            // The last worker that tried it stopped without a word, and nobody will try again.
            if ($event->state === SchedulerEventStateEnum::Failed) {
                TellAboutFailedSchedulerEventAction::run($event);
            }

            return;
        }

        try {
            match ($event->event_type) {
                SchedulerEventTypeEnum::Publish => $this->publish($event),
                SchedulerEventTypeEnum::Unpublish => $this->unpublish($event),
                SchedulerEventTypeEnum::ReviewReminder => $this->sendReminder($event),
                SchedulerEventTypeEnum::Embargo => $event->markExecuted(),
            };
        } catch (ScheduledPublishAuthorizationException $exception) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, $exception->reason);
        } catch (EmbargoActiveException) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedEmbargo, 'embargo_active');
        } catch (ReleaseWindowClosedException $releaseWindowClosed) {
            $nextOpensAt = $releaseWindowClosed->nextOpensAt;
            $originallyScheduledFor = $event->scheduled_for;

            $event->markSkippedUntilReleaseWindowOpens('release_window_closed', $nextOpensAt);

            Log::warning('Scheduled publish deferred: release window closed.', [
                'scheduler_event_id' => $event->getKey(),
                'workspace_id' => $event->workspace_id,
                'originally_scheduled_for' => $originallyScheduledFor->toDateTimeString(),
                'next_opens_at' => $nextOpensAt?->toDateTimeString(),
            ]);
        } catch (LiveEditConflictException $conflict) {
            $this->stopForLiveChanges($event, $conflict);

            return;
        } catch (PublishBlockedByChecksException $blocked) {
            $event->markFailed($blocked, $this->whatTheChecksFound($event, $blocked));
            report($blocked);
        } catch (Throwable $failure) {
            report($failure);

            // A step after the publish failed, such as clearing a cache. The site is live, and trying again would only fail.
            if ($event->event_type === SchedulerEventTypeEnum::Publish
                && $event->workspace()->first()?->status === WorkspaceStatusEnum::Published) {
                $event->markExecuted();

                return;
            }

            $event->markFailed($failure);
        }

        TellAboutFailedSchedulerEventAction::run($event);
    }

    private function whatTheChecksFound(SchedulerEvent $event, PublishBlockedByChecksException $blocked): ?string
    {
        if (! $event->workspace instanceof Workspace) {
            return null;
        }

        return implode(' ', array_map(
            static fn (PublishBlockerData $blocker): string => $blocker->message,
            ListPublishBlockersAction::run($event->workspace, $blocked->checkResults),
        ));
    }

    /**
     * Trying again finds the same live changes until a person decides what
     * happens to them, so the schedule ends here and that person is told.
     */
    private function stopForLiveChanges(SchedulerEvent $event, LiveEditConflictException $conflict): void
    {
        $event->last_failure_message = Str::limit($conflict->getMessage(), 1000, '');
        $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'live_changed');

        Log::warning('Scheduled publish stopped: the live site changed after the draft was started.', [
            'scheduler_event_id' => $event->getKey(),
            'workspace_id' => $event->workspace_id,
        ]);

        if (! $event->workspace instanceof Workspace) {
            return;
        }

        TellAboutFailedSchedulerEventAction::run($event, new ScheduledPublishConflictNotification(
            $event->workspace,
            DescribeLiveEditConflictsAction::run($conflict->conflicts, $conflict->differences),
        ));
    }

    private function canClaim(SchedulerEvent $event): bool
    {
        if (in_array($event->state, [
            SchedulerEventStateEnum::Scheduled,
            SchedulerEventStateEnum::SkippedEmbargo,
            SchedulerEventStateEnum::SkippedReleaseWindow,
        ], true)) {
            return true;
        }

        if ($event->state === SchedulerEventStateEnum::Failed) {
            return $event->failure_count < $event->maximumAttempts()
                && ($event->next_attempt_at === null || $event->next_attempt_at->lessThanOrEqualTo(now()));
        }

        $staleAfterMinutes = config('capell.publishing-studio.scheduler.stale_after_minutes', 60);
        $staleAfterMinutes = is_numeric($staleAfterMinutes) ? max(16, (int) $staleAfterMinutes) : 60;

        return $event->state === SchedulerEventStateEnum::Executing
            && $event->failure_count < $event->maximumAttempts()
            && $event->claimed_at !== null
            && $event->claimed_at->lessThanOrEqualTo(now()->subMinutes($staleAfterMinutes));
    }

    private function publish(SchedulerEvent $event): void
    {
        $workspace = $event->workspace;

        if (! $workspace instanceof Workspace) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'workspace_missing');

            return;
        }

        if ($this->isStale($event, $workspace)) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'schedule_superseded');

            return;
        }

        // Its end date has gone by as well. Published now, nothing would take it off the site again.
        if ($workspace->unpublish_at?->isPast() === true) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'unpublish_date_passed');

            return;
        }

        $actor = $event->actor;

        // The publisher asks about their rights as well, so the same site stays open for it. Afterwards, also after an
        // error, the one that was open before is open again.
        PermissionTeamContext::run(
            ReauthorizeScheduledPublishAction::run($event, $workspace),
            static fn (): Version => (new Publisher)->publish($workspace, publishedBy: $actor instanceof Authenticatable ? $actor : null),
            $actor,
        );
        $event->markExecuted();
    }

    private function unpublish(SchedulerEvent $event): void
    {
        $workspace = $event->workspace;

        if (! $workspace instanceof Workspace) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'workspace_missing');

            return;
        }

        if ($this->isStale($event, $workspace)) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'schedule_superseded');

            return;
        }

        if ($workspace->status !== WorkspaceStatusEnum::Published) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'not_published');

            return;
        }

        if (ExpireWorkspacePublicVisibilityAction::run($workspace, $event->scheduled_for) === []) {
            $event->markSkipped(SchedulerEventStateEnum::SkippedStale, 'no_page_left');

            return;
        }

        $event->markExecuted();
    }

    private function sendReminder(SchedulerEvent $event): void
    {
        SendWorkspaceReviewReminderAction::run($event);
        $event->markExecuted();
    }

    private function isStale(SchedulerEvent $event, Workspace $workspace): bool
    {
        // Publishing saves the workspace after its end date was set, so the time of that save says nothing about the end date.
        if ($event->event_type === SchedulerEventTypeEnum::Unpublish && $workspace->unpublish_at !== null) {
            return ! $workspace->unpublish_at->equalTo($event->scheduled_for);
        }

        return $workspace->updated_at !== null
            && $workspace->updated_at->getTimestamp() > $event->schedule_version;
    }
}
