<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use RuntimeException;

final class ScheduledPublishAuthorizationException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
