<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Data\SchedulerRecoveryStatusData;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static SchedulerRecoveryStatusData run() */
final class BuildSchedulerRecoveryStatusAction
{
    use AsFake;
    use AsObject;

    public function handle(): SchedulerRecoveryStatusData
    {
        $configuredAttempts = config('capell.publishing-studio.scheduler.max_attempts', 5);
        $configuredStaleMinutes = config('capell.publishing-studio.scheduler.stale_after_minutes', 60);
        $maximumAttempts = is_numeric($configuredAttempts) ? max(1, (int) $configuredAttempts) : 5;
        $staleAfterMinutes = is_numeric($configuredStaleMinutes) ? max(16, (int) $configuredStaleMinutes) : 60;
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
