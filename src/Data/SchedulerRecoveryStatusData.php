<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

use Spatie\LaravelData\Data;

final class SchedulerRecoveryStatusData extends Data
{
    public function __construct(
        public int $stuckCount,
        public int $exhaustedCount,
        public ?int $oldestAgeMinutes,
    ) {}
}
