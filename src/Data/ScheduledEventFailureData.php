<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

use Spatie\LaravelData\Data;

/** What a person is told about a scheduled publish or unpublish that did not happen. */
final class ScheduledEventFailureData extends Data
{
    public function __construct(
        public string $title,
        public string $summary,
        public string $reason,
        public ?string $nextStep,
        public string $linkLabel,
        public ?string $url,
    ) {}
}
