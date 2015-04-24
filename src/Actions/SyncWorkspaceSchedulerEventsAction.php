<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Data\WorkspaceSchedulerMetadataData;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SyncWorkspaceSchedulerEventsAction
{
    use AsFake;
    use AsObject;

    /** @param list<SchedulerEventTypeEnum> $explicitEventTypes */
    public function handle(
        Workspace $workspace,
        ?WorkspaceSchedulerMetadataData $metadata = null,
        ?Authenticatable $actor = null,
        array $explicitEventTypes = [],
    ): void {
        $displayTimezone = $metadata->displayTimezone ?? config()->string('app.timezone', 'UTC');

        DB::transaction(function () use ($workspace, $displayTimezone, $actor, $explicitEventTypes): void {
            // Serialise successor creation even when no scheduler row exists yet.
            $lockedWorkspace = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

            $this->sync($lockedWorkspace, SchedulerEventTypeEnum::Publish, $lockedWorkspace->publish_at, $displayTimezone, $actor, in_array(SchedulerEventTypeEnum::Publish, $explicitEventTypes, true));
            $this->sync($lockedWorkspace, SchedulerEventTypeEnum::Unpublish, $lockedWorkspace->unpublish_at, $displayTimezone, $actor, in_array(SchedulerEventTypeEnum::Unpublish, $explicitEventTypes, true));
            $this->sync($lockedWorkspace, SchedulerEventTypeEnum::Embargo, $lockedWorkspace->embargo_until, $displayTimezone, $actor, in_array(SchedulerEventTypeEnum::Embargo, $explicitEventTypes, true));
            $this->sync($lockedWorkspace, SchedulerEventTypeEnum::ReviewReminder, $lockedWorkspace->review_reminder_at, $displayTimezone, $actor, in_array(SchedulerEventTypeEnum::ReviewReminder, $explicitEventTypes, true));
        });
    }

    private function sync(
        Workspace $workspace,
        SchedulerEventTypeEnum $eventType,
        ?CarbonImmutable $scheduledFor,
        string $displayTimezone,
        ?Authenticatable $actor,
        bool $explicitIntent,
    ): void {
        $sourceType = $workspace->getMorphClass();
        $idempotencyKey = $scheduledFor instanceof CarbonImmutable
            ? $this->idempotencyKey($workspace, $eventType, $scheduledFor)
            : null;

        SchedulerEvent::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $workspace->id)
            ->where('event_type', $eventType->value)
            ->whereIn('state', [
                SchedulerEventStateEnum::Scheduled->value,
                SchedulerEventStateEnum::Failed->value,
                SchedulerEventStateEnum::SkippedEmbargo->value,
                SchedulerEventStateEnum::SkippedReleaseWindow->value,
            ])
            ->when(
                $scheduledFor instanceof CarbonImmutable,
                fn (Builder $query): Builder => $query
                    ->where('scheduled_for', '!=', $scheduledFor)
                    // A release window can move execution without changing the intent.
                    ->where('idempotency_key', '!=', $idempotencyKey)
                    ->where('idempotency_key', 'not like', $idempotencyKey . ':after:%'),
            )
            ->update([
                'state' => SchedulerEventStateEnum::Cancelled->value,
                'skipped_reason' => 'superseded',
                'claimed_at' => null,
                'updated_at' => now(),
            ]);

        if (! $scheduledFor instanceof CarbonImmutable || $idempotencyKey === null) {
            return;
        }

        $event = SchedulerEvent::withTrashed()
            ->where('source_type', $sourceType)
            ->where('source_id', $workspace->id)
            ->where('event_type', $eventType->value)
            ->where(function (Builder $query) use ($idempotencyKey): void {
                $query->where('idempotency_key', $idempotencyKey)
                    ->orWhere('idempotency_key', 'like', $idempotencyKey . ':after:%');
            })
            ->lockForUpdate()
            ->latest('id')
            ->first();
        $predecessor = null;

        if ($event instanceof SchedulerEvent) {
            if ($explicitIntent && in_array($event->state, [
                SchedulerEventStateEnum::Cancelled,
                SchedulerEventStateEnum::SkippedStale,
            ], true) && ! $event->trashed()) {
                // Keep terminal history and its deliveries immutable while recording a fresh intent.
                $predecessor = $event;
                $idempotencyKey .= ':after:' . $event->id;
                $event = null;
            } elseif ($event->state !== SchedulerEventStateEnum::Scheduled || $event->trashed()) {
                // Reconciliation and metadata edits must not reset execution or retry state.
                return;
            }
        }

        $event ??= new SchedulerEvent([
            'idempotency_key' => $idempotencyKey,
        ]);
        $isNewEvent = ! $event->exists;
        $actorType = $actor?->getMorphClass();
        $actorId = $actor?->getKey();
        $predecessorActorType = $predecessor instanceof SchedulerEvent ? $predecessor->actor_type : null;
        $predecessorActorId = $predecessor instanceof SchedulerEvent ? $predecessor->actor_id : null;

        $event->fill([
            'event_type' => $eventType,
            'state' => SchedulerEventStateEnum::Scheduled,
            'source_type' => $sourceType,
            'source_id' => $workspace->id,
            'workspace_id' => $workspace->id,
            'site_id' => $this->siteId($workspace),
            'owner_type' => $isNewEvent ? $actorType ?? $predecessor?->owner_type : $event->owner_type,
            'owner_id' => $isNewEvent ? $actorId ?? $predecessor?->owner_id : $event->owner_id,
            'scheduled_for' => $scheduledFor,
            'display_timezone' => $displayTimezone,
            'schedule_version' => $workspace->updated_at?->getTimestamp() ?? now()->getTimestamp(),
            'actor_type' => $isNewEvent || $explicitIntent ? $actorType ?? $predecessorActorType ?? $event->actor_type : $event->actor_type,
            'actor_id' => $isNewEvent || $explicitIntent ? $actorId ?? $predecessorActorId ?? $event->actor_id : $event->actor_id,
            'claimed_at' => null,
            'last_failure_class' => null,
            'last_failure_message' => null,
            'skipped_reason' => null,
            'metadata' => [
                'workspace_status' => $workspace->status->value,
            ],
        ]);
        $event->save();
    }

    private function idempotencyKey(Workspace $workspace, SchedulerEventTypeEnum $eventType, CarbonImmutable $scheduledFor): string
    {
        return implode(':', ['workspace', (string) $workspace->id, $eventType->value, (string) $scheduledFor->getTimestamp()]);
    }

    private function siteId(Workspace $workspace): ?int
    {
        $page = Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('site_id')
            ->first(['id', 'site_id']);

        return $page instanceof Page && is_numeric($page->site_id) ? (int) $page->site_id : null;
    }
}
