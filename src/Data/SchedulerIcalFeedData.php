<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

final readonly class SchedulerIcalFeedData
{
    public function __construct(
        public string $body,
        public string $etag,
        public string $lastModified,
    ) {}
}
