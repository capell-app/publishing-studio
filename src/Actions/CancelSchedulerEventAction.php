<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\SchedulePublishAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class CancelSchedulerEventAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerEvent $event, ?Authenticatable $actor = null): void
    {
        DB::transaction(function () use ($event, $actor): void {
            $workspace = Workspace::query()->whereKey($event->workspace_id)->lockForUpdate()->first();
            $currentEvent = SchedulerEvent::query()->whereKey($event->id)->lockForUpdate()->first();

            if (! $currentEvent instanceof SchedulerEvent || ! in_array($currentEvent->state, [
                SchedulerEventStateEnum::Scheduled,
                SchedulerEventStateEnum::Failed,
                SchedulerEventStateEnum::SkippedEmbargo,
                SchedulerEventStateEnum::SkippedReleaseWindow,
            ], true)) {
                return;
            }

            if ($workspace instanceof Workspace) {
                match ($currentEvent->event_type) {
                    SchedulerEventTypeEnum::Publish => (new SchedulePublishAction)->unschedule($workspace, $actor),
                    SchedulerEventTypeEnum::Unpublish => $this->clearWorkspaceDate($workspace, 'unpublish_at', $actor),
                    SchedulerEventTypeEnum::Embargo => $this->clearWorkspaceDate($workspace, 'embargo_until', $actor),
                    SchedulerEventTypeEnum::ReviewReminder => $this->clearWorkspaceDate($workspace, 'review_reminder_at', $actor),
                };
            }

            $currentEvent->state = SchedulerEventStateEnum::Cancelled;
            $currentEvent->claimed_at = null;
            $currentEvent->skipped_reason = 'cancelled_by_editor';
            $currentEvent->save();

            $event->setRawAttributes($currentEvent->getAttributes(), true);
        });
    }

    private function clearWorkspaceDate(Workspace $workspace, string $field, ?Authenticatable $actor): void
    {
        $workspace->setAttribute($field, null);
        $workspace->save();

        SyncWorkspaceSchedulerEventsAction::run($workspace, actor: $actor);
    }
}
