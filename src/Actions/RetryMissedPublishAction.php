<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Publishes a workspace whose scheduled moment passed without it, now and as
 * the person who asks. It takes the scheduler's own way, so the approval, the
 * embargo, the release window, the checks and this person's right to publish
 * are all asked again.
 *
 * @method static SchedulerEvent|null run(Workspace $workspace, Authenticatable&Model $actor)
 */
final class RetryMissedPublishAction
{
    use AsFake;
    use AsObject;

    /** @return SchedulerEvent|null how it ended, or null when there was nothing to try again */
    public function handle(Workspace $workspace, Authenticatable&Model $actor): ?SchedulerEvent
    {
        Gate::forUser($actor)->authorize('publish', $workspace);

        $event = DB::transaction(function () use ($workspace, $actor): ?SchedulerEvent {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->first();

            if (! $lockedWorkspace instanceof Workspace || ! $lockedWorkspace->didNotGoLive()) {
                return null;
            }

            if ($lockedWorkspace->latestPublishEvent === null) {
                SyncWorkspaceSchedulerEventsAction::run($lockedWorkspace, actor: $actor, explicitEventTypes: [SchedulerEventTypeEnum::Publish]);
            }

            $latest = $lockedWorkspace->latestPublishEvent()->first();
            $event = $latest instanceof SchedulerEvent ? SchedulerEvent::query()->whereKey($latest->id)->lockForUpdate()->first() : null;

            // The scheduler may have taken it up again since the screen was drawn.
            if (! $event instanceof SchedulerEvent || ! in_array($event->state, [
                SchedulerEventStateEnum::Scheduled,
                SchedulerEventStateEnum::Failed,
                SchedulerEventStateEnum::SkippedStale,
            ], true)) {
                return null;
            }

            $event->state = SchedulerEventStateEnum::Scheduled;
            $event->actor()->associate($actor);
            $event->schedule_version = $lockedWorkspace->updated_at?->getTimestamp() ?? now()->getTimestamp();
            $event->claimed_at = null;
            $event->next_attempt_at = null;
            $event->skipped_reason = null;
            $event->last_failure_class = null;
            $event->last_failure_message = null;
            $event->save();

            TellAboutFailedSchedulerEventAction::markTold($event, $actor);

            return $event;
        });

        if (! $event instanceof SchedulerEvent) {
            return null;
        }

        ExecuteSchedulerEventAction::run($event);

        return $event->refresh();
    }
}
