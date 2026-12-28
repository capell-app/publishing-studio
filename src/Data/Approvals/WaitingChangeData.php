<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data\Approvals;

use Spatie\LaravelData\Data;

/** One thing a draft changes: what it is, and the words before and after when it has any. */
final class WaitingChangeData extends Data
{
    public function __construct(
        public string $name,
        public ?string $before = null,
        public ?string $after = null,
    ) {}
}
