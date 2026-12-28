<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Exceptions\IndistinguishableRecordsException;
use Capell\PublishingStudio\Exceptions\InvalidSchedulerMetadataException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says in plain words why a scheduled publish or unpublish did not happen.
 * An error nobody wrote for a reader stays in the log and the Content
 * Scheduler: it can hold a query or a path.
 *
 * @method static string run(SchedulerEvent|null $event)
 */
final class DescribeSchedulerFailureAction
{
    use AsFake;
    use AsObject;

    /** Failures whose stored message is written for the person who reads it. */
    private const array WRITTEN_FOR_PEOPLE = [
        IndistinguishableRecordsException::class,
        InvalidSchedulerMetadataException::class,
        PublishBlockedByChecksException::class,
        RecordInUseException::class,
        StaleWorkspaceException::class,
        'stale_execution',
    ];

    /** Reasons the scheduler records when it leaves an event alone for good. */
    private const array SKIPPED = [
        'actor_missing',
        'actor_inactive',
        'actor_publish_permission_revoked',
        'schedule_superseded',
        'unpublish_date_passed',
    ];

    public function handle(?SchedulerEvent $event): string
    {
        if (! $event instanceof SchedulerEvent || ! in_array($event->state, [SchedulerEventStateEnum::Failed, SchedulerEventStateEnum::SkippedStale], true)) {
            return $this->line('not_started');
        }

        $message = trim((string) $event->last_failure_message);

        if ($event->state === SchedulerEventStateEnum::SkippedStale) {
            return match (true) {
                $event->skipped_reason === 'live_changed' && $message !== '' => $message,
                in_array($event->skipped_reason, self::SKIPPED, true) => $this->line((string) $event->skipped_reason),
                default => $this->line('server_error'),
            };
        }

        return match (true) {
            $event->last_failure_class === UrlCollisionException::class => $this->line('address_taken'),
            $message !== '' && in_array($event->last_failure_class, self::WRITTEN_FOR_PEOPLE, true) => $message,
            default => $this->line('server_error'),
        };
    }

    private function line(string $key): string
    {
        return (string) __('capell-publishing-studio::scheduler.did_not_run.reasons.' . $key);
    }
}
