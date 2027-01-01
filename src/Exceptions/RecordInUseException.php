<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as DetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use LogicException;
use PDOException;

/**
 * Nothing was saved, because somebody else changed the same record first or is changing it right now. The message is for
 * the person who pressed Save, whose words are still on the screen.
 */
final class RecordInUseException extends LogicException implements TellsPeopleWhy
{
    public static function changedElsewhere(): self
    {
        return new self(__('capell-publishing-studio::workspace.record_in_use.changed'));
    }

    /**
     * Runs a transaction. When it cannot get a lock in time, or the database ends it to let another one through, that is
     * said in plain words.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $transaction
     * @param  string  $line  What the person is told, by its key under `workspace.record_in_use`.
     * @return TResult
     */
    public static function unlessBusy(Closure $transaction, string $line = 'busy'): mixed
    {
        try {
            return $transaction();
        } catch (PDOException $pdoException) {
            throw_unless(self::isAboutLocks($pdoException), $pdoException);

            throw new self(__('capell-publishing-studio::workspace.record_in_use.' . $line), previous: $pdoException);
        }
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }

    private static function isAboutLocks(PDOException $exception): bool
    {
        $container = Container::getInstance();
        $detector = $container->bound(DetectorContract::class) ? $container->make(DetectorContract::class) : new ConcurrencyErrorDetector;

        // PostgreSQL's own code for a lock that took too long, which Laravel does not list.
        return (string) $exception->getCode() === '55P03' || $detector->causedByConcurrencyError($exception);
    }
}
