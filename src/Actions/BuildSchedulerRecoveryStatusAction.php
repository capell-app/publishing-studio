<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Data\SchedulerRecoveryStatusData;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildSchedulerRecoveryStatusAction
{
    use AsObject;

    public function handle(): SchedulerRecoveryStatusData
    {
        $maximumAttempts = max(1, (int) config('capell.publishing-studio.scheduler.max_attempts', 5));
        $staleAfterMinutes = max(16, (int) config('capell.publishing-studio.scheduler.stale_after_minutes', 60));
        $stuckQuery = SchedulerEvent::query()
            ->where('state', SchedulerEventStateEnum::Executing->value)
            ->where('claimed_at', '<=', now()->subMinutes($staleAfterMinutes));
        $oldest = (clone $stuckQuery)->oldest('claimed_at')->first(['claimed_at']);
        $exhaustedCount = SchedulerEvent::query()
            ->where('state', SchedulerEventStateEnum::Failed->value)
            ->where('failure_count', '>=', $maximumAttempts)
            ->count();

        return new SchedulerRecoveryStatusData(
            stuckCount: (clone $stuckQuery)->count(),
            exhaustedCount: $exhaustedCount,
            oldestAgeMinutes: $oldest?->claimed_at !== null ? (int) $oldest->claimed_at->diffInMinutes(now()) : null,
        );
    }
}
