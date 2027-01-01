<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use LogicException;

/** Nothing was rolled back, for a reason the person can read. */
final class RollbackRefusedException extends LogicException implements TellsPeopleWhy
{
    /** @param  string|null  $why  what the person is told, where the message is written for the log */
    public function __construct(string $message, private readonly ?string $why = null)
    {
        parent::__construct($message);
    }

    public function whyForPeople(): string
    {
        return $this->why ?? $this->getMessage();
    }
}
