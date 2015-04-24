<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\ScheduledPublishAuthorizationException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        } catch (Throwable $failure) {
            $event->markFailed($failure);
            report($failure);
        }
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

        ReauthorizeScheduledPublishAction::run($event, $workspace);

        (new Publisher)->publish($workspace, publishedBy: $event->actor instanceof Authenticatable ? $event->actor : null);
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

        ExpireWorkspacePublicVisibilityAction::run($workspace, $event->scheduled_for);
        $event->markExecuted();
    }

    private function sendReminder(SchedulerEvent $event): void
    {
        SendWorkspaceReviewReminderAction::run($event);
        $event->markExecuted();
    }

    private function isStale(SchedulerEvent $event, Workspace $workspace): bool
    {
        return $workspace->updated_at !== null
            && $workspace->updated_at->getTimestamp() > $event->schedule_version;
    }
}
