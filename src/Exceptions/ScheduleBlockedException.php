<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Data\PublishBlockerData;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;

/** The workspace could not go live as it is now, so it is not scheduled. */
final class ScheduleBlockedException extends InvalidScheduleException
{
    /** @param  non-empty-list<PublishBlockerData>  $blockers */
    public function __construct(
        Workspace $workspace,
        CarbonImmutable $requestedAt,
        public readonly array $blockers,
    ) {
        parent::__construct($workspace, $requestedAt, implode(' ', array_map(
            static fn (PublishBlockerData $blocker): string => $blocker->message,
            $blockers,
        )));
    }
}
