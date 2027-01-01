<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use RuntimeException;

class PublishBlockedByChecksException extends RuntimeException implements TellsPeopleWhy
{
    /** @param array<int, PublishCheckResult> $checkResults */
    public function __construct(public readonly array $checkResults)
    {
        parent::__construct('Publish blocked by failing checks: ' . implode(', ', array_map(
            fn (PublishCheckResult $result): string => $result->identifier,
            array_filter($checkResults, fn (PublishCheckResult $result): bool => $result->isError() && ! $result->isClean()),
        )));
    }

    public function whyForPeople(): string
    {
        $found = [];

        foreach ($this->checkResults as $result) {
            foreach ($result->isError() ? $result->messages : [] as $index => $message) {
                if ($result->blocking === null || in_array($index, $result->blocking, true)) {
                    $found[] = $message;
                }
            }
        }

        return (string) __('capell-publishing-studio::workspace.publish_refused.checks', ['found' => implode(' ', $found)]);
    }
}
