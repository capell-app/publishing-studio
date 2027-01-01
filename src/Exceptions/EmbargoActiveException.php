<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonInterface;
use RuntimeException;

final class EmbargoActiveException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(
        public readonly Workspace $workspace,
        public readonly CarbonInterface $embargoUntil,
    ) {
        parent::__construct(sprintf(
            'Workspace #%d cannot be published before its embargo date: %s.',
            $workspace->id,
            $embargoUntil->toDateTimeString(),
        ));
    }

    public function whyForPeople(): string
    {
        return (string) __('capell-publishing-studio::workspace.publish_refused.embargo', [
            'time' => $this->embargoUntil->isoFormat('LLL') . ' (' . $this->embargoUntil->getTimezone()->getName() . ')',
        ]);
    }
}
