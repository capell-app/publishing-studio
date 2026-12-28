<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\PublishingStudio\Actions\ListPublishBlockersAction;
use Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction;
use Capell\PublishingStudio\Actions\ValidateWorkspaceSchedulerMetadataAction;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\InvalidScheduleException;
use Capell\PublishingStudio\Exceptions\InvalidSchedulerMetadataException;
use Capell\PublishingStudio\Exceptions\ScheduleBlockedException;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Transition an Approved workspace into the Scheduled state, recording when
 * it should be auto-published. The actual publish is performed later by the
 * durable scheduler event path invoked by {@see PublishScheduledPublishingStudioJob}.
 */
class SchedulePublishAction
{
    /**
     * @throws InvalidScheduleException a {@see ScheduleBlockedException} when a check would stop the publish
     * @throws InvalidSchedulerMetadataException
     */
    public function schedule(
        Workspace $workspace,
        CarbonImmutable $scheduledFor,
        ?Authenticatable $actor = null,
        ?string $notes = null,
    ): Workspace {
        $this->refuseWhatCannotGoLive($workspace, $scheduledFor);

        $previousStatus = $workspace->status;
        $scheduledWorkspace = DB::transaction(function () use ($workspace, $scheduledFor, $actor, &$previousStatus): Workspace {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedWorkspace->status !== WorkspaceStatusEnum::Approved
                && $lockedWorkspace->status !== WorkspaceStatusEnum::Scheduled) {
                throw InvalidScheduleException::wrongStatus($lockedWorkspace, $scheduledFor);
            }

            if ($scheduledFor->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw InvalidScheduleException::mustBeInFuture($lockedWorkspace, $scheduledFor);
            }

            $metadata = ValidateWorkspaceSchedulerMetadataAction::run($lockedWorkspace, ['publish_at' => $scheduledFor]);
            $previousStatus = $lockedWorkspace->status;

            $lockedWorkspace->status = WorkspaceStatusEnum::Scheduled;
            $lockedWorkspace->publish_at = $metadata->publishAt;
            $lockedWorkspace->save();

            SyncWorkspaceSchedulerEventsAction::run($lockedWorkspace, $metadata, $actor, [SchedulerEventTypeEnum::Publish]);

            return $lockedWorkspace->refresh();
        });

        $workspace->setRawAttributes($scheduledWorkspace->getAttributes(), true);

        event(new WorkspaceStateChanged(
            $workspace,
            $previousStatus,
            $workspace->status,
            WorkspaceTransitionEnum::Scheduled->value,
            $actor,
            $notes,
        ));

        return $workspace;
    }

    /**
     * Cancel a pending schedule and return the workspace to Approved state.
     */
    public function unschedule(
        Workspace $workspace,
        ?Authenticatable $actor = null,
        ?string $notes = null,
    ): Workspace {
        $previousStatus = $workspace->status;
        $didUnschedule = false;
        $unscheduledWorkspace = DB::transaction(function () use ($workspace, $actor, &$previousStatus, &$didUnschedule): Workspace {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedWorkspace->status !== WorkspaceStatusEnum::Scheduled) {
                return $lockedWorkspace;
            }

            $previousStatus = $lockedWorkspace->status;
            $lockedWorkspace->status = WorkspaceStatusEnum::Approved;
            $lockedWorkspace->publish_at = null;
            $lockedWorkspace->save();

            SyncWorkspaceSchedulerEventsAction::run($lockedWorkspace, actor: $actor);
            $didUnschedule = true;

            return $lockedWorkspace->refresh();
        });

        $workspace->setRawAttributes($unscheduledWorkspace->getAttributes(), true);

        if (! $didUnschedule) {
            return $workspace;
        }

        event(new WorkspaceStateChanged(
            $workspace,
            $previousStatus,
            $workspace->status,
            WorkspaceTransitionEnum::Unscheduled->value,
            $actor,
            $notes,
        ));

        return $workspace;
    }

    /**
     * The checks run now, while somebody is there to read what they find. They
     * read every page, so they run before the workspace is locked.
     */
    private function refuseWhatCannotGoLive(Workspace $workspace, CarbonImmutable $scheduledFor): void
    {
        $current = Workspace::query()->whereKey($workspace->getKey())->firstOrFail();

        // The wrong status or a time in the past is refused below, with its own message.
        if (! in_array($current->status, [WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled], true)
            || $scheduledFor->lessThanOrEqualTo(CarbonImmutable::now())) {
            return;
        }

        $blockers = ListPublishBlockersAction::run($current);

        if ($blockers !== []) {
            throw new ScheduleBlockedException($current, $scheduledFor, $blockers);
        }
    }
}
