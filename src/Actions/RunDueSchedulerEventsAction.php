<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RunDueSchedulerEventsAction
{
    use AsFake;
    use AsObject;

    public function handle(int $limit = 50, bool $includePublish = true): int
    {
        $this->syncLegacyDueEvents($limit, $includePublish);

        $processedCount = 0;
        $eventTypes = [
            SchedulerEventTypeEnum::Unpublish->value,
            SchedulerEventTypeEnum::ReviewReminder->value,
        ];

        if ($includePublish) {
            $eventTypes[] = SchedulerEventTypeEnum::Publish->value;
        }

        SchedulerEvent::query()
            ->whereIn('event_type', $eventTypes)
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('state', [
                        SchedulerEventStateEnum::Scheduled->value,
                        SchedulerEventStateEnum::SkippedEmbargo->value,
                        SchedulerEventStateEnum::SkippedReleaseWindow->value,
                    ])
                    ->orWhere(function (Builder $failedQuery): void {
                        $maximumAttempts = config('capell.publishing-studio.scheduler.max_attempts', 5);
                        $maximumAttempts = is_numeric($maximumAttempts) ? max(1, (int) $maximumAttempts) : 5;

                        $failedQuery
                            ->where('state', SchedulerEventStateEnum::Failed->value)
                            ->where('failure_count', '<', $maximumAttempts)
                            ->where(function (Builder $dueRetryQuery): void {
                                $dueRetryQuery
                                    ->whereNull('next_attempt_at')
                                    ->orWhere('next_attempt_at', '<=', now());
                            });
                    })
                    ->orWhere(function (Builder $staleExecutingQuery): void {
                        $maximumAttempts = config('capell.publishing-studio.scheduler.max_attempts', 5);
                        $maximumAttempts = is_numeric($maximumAttempts) ? max(1, (int) $maximumAttempts) : 5;

                        $staleAfterMinutes = config('capell.publishing-studio.scheduler.stale_after_minutes', 60);
                        $staleAfterMinutes = is_numeric($staleAfterMinutes) ? max(16, (int) $staleAfterMinutes) : 60;

                        $staleExecutingQuery
                            ->where('state', SchedulerEventStateEnum::Executing->value)
                            ->where('failure_count', '<', $maximumAttempts)
                            ->where('claimed_at', '<=', now()->subMinutes($staleAfterMinutes));
                    });
            })
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->limit($limit)
            ->pluck('id')
            ->each(function (mixed $id) use (&$processedCount): void {
                // Read one at a time: an event may be about a workspace that the one before it has just published.
                $event = SchedulerEvent::query()->find($id);

                if ($event instanceof SchedulerEvent) {
                    ExecuteSchedulerEventAction::run($event);
                    $processedCount++;
                }
            });

        return $processedCount;
    }

    private function syncLegacyDueEvents(int $limit, bool $includePublish): void
    {
        if (! WorkspaceSchema::hasWorkspaceTable() || ! Schema::hasTable(TableName::resolve('publishing_scheduler_events'))) {
            return;
        }

        $columns = $includePublish
            ? [
                SchedulerEventTypeEnum::Publish->value => 'publish_at',
                SchedulerEventTypeEnum::Unpublish->value => 'unpublish_at',
                SchedulerEventTypeEnum::ReviewReminder->value => 'review_reminder_at',
            ]
            : [
                SchedulerEventTypeEnum::Unpublish->value => 'unpublish_at',
                SchedulerEventTypeEnum::ReviewReminder->value => 'review_reminder_at',
            ];
        $remaining = $limit;
        $workspaceMorphClass = (new Workspace)->getMorphClass();

        foreach ($columns as $eventType => $column) {
            if ($remaining <= 0) {
                return;
            }

            $type = SchedulerEventTypeEnum::from($eventType);
            $workspaces = Workspace::query()
                ->where($column, '<=', now())
                ->whereNotExists(function (QueryBuilder $query) use ($column, $type, $workspaceMorphClass): void {
                    $query
                        ->selectRaw('1')
                        ->from(TableName::resolve('publishing_scheduler_events'))
                        ->where(TableName::resolve('publishing_scheduler_events') . '.source_type', $workspaceMorphClass)
                        ->whereColumn(TableName::resolve('publishing_scheduler_events') . '.source_id', TableName::resolve('workspaces') . '.id')
                        ->where(TableName::resolve('publishing_scheduler_events') . '.event_type', $type->value)
                        ->whereColumn(TableName::resolve('publishing_scheduler_events') . '.scheduled_for', TableName::resolve('workspaces') . '.' . $column)
                        ->where(TableName::resolve('publishing_scheduler_events') . '.state', '!=', SchedulerEventStateEnum::Cancelled->value);
                })
                ->orderBy($column)
                ->limit($remaining)
                ->get();

            $workspaces->each(function (Workspace $workspace) use ($type): void {
                SyncWorkspaceSchedulerEventsAction::run($workspace, explicitEventTypes: [$type]);
            });

            $remaining -= $workspaces->count();
        }
    }
}
