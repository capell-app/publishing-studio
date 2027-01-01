<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\PublishingStudio\Data\ScheduledEventFailureData;
use Capell\PublishingStudio\Enums\SchedulerDeliveryStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\SchedulerDelivery;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\ScheduledEventFailedNotification;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification as BellNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\Notification as MailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells the person who scheduled it that a publish or an unpublish did not
 * happen, by mail and in the bell. Once for each schedule: the scheduler tries
 * several times, and nobody needs the same message five times.
 *
 * @method static bool run(SchedulerEvent $event, ?MailNotification $mail = null)
 */
final class TellAboutFailedSchedulerEventAction
{
    use AsFake;
    use AsObject;

    /** Somebody who is told on the screen does not need the message as well. */
    public static function markTold(SchedulerEvent $event, Model $person): void
    {
        (new self)->claim($event, $person);
    }

    /**
     * @param  MailNotification|null  $mail  sent in place of the general one, when there is more to say
     * @return bool whether somebody was told now
     */
    public function handle(SchedulerEvent $event, ?MailNotification $mail = null): bool
    {
        // Failing to tell somebody must never stop the scheduler from going on with the next event.
        try {
            // Read again: a publish that failed half-way leaves its own unsaved changes on the workspace it was given.
            $workspace = $event->workspace()->first();
            $recipients = $this->recipients($event);

            if (! $workspace instanceof Workspace || $recipients === []
                || config('capell.publishing-studio.notifications.enabled', true) !== true
                || ! $this->isMissed($event, $workspace)) {
                return false;
            }

            // Written before the claim: a message that cannot be written must not use up the one time somebody is told.
            $failure = $this->describe($event, $workspace);

            if (! $this->claim($event, $recipients[0])) {
                return false;
            }
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        foreach ($recipients as $recipient) {
            try {
                Notification::send($recipient, $mail ?? new ScheduledEventFailedNotification($failure));
            } catch (Throwable $throwable) {
                report($throwable);
            }

            $this->ring($recipient, $failure);
        }

        return true;
    }

    /** An event that a newer decision replaced is not a failure. */
    private function isMissed(SchedulerEvent $event, Workspace $workspace): bool
    {
        if (! in_array($event->state, [SchedulerEventStateEnum::Failed, SchedulerEventStateEnum::SkippedStale], true)) {
            return false;
        }

        return match ($event->event_type) {
            SchedulerEventTypeEnum::Publish => $workspace->status === WorkspaceStatusEnum::Scheduled
                && $workspace->publish_at?->isFuture() === false,
            // A take-down is only skipped when there is nothing left for it to do.
            SchedulerEventTypeEnum::Unpublish => $event->state === SchedulerEventStateEnum::Failed
                && $workspace->status === WorkspaceStatusEnum::Published
                && $workspace->unpublish_at?->equalTo($event->scheduled_for) === true,
            default => false,
        };
    }

    /**
     * The person who scheduled it. When they can no longer act on it, the owner or whoever made the workspace, who can.
     * Somebody who only lost the right still has an account and waits for what they planned, so they are told as well.
     *
     * @return list<Model>
     */
    private function recipients(SchedulerEvent $event): array
    {
        $people = array_values(array_filter(
            [$event->actor, $event->owner, $event->workspace?->creator],
            static fn (mixed $person): bool => $person instanceof Model && $person instanceof Authenticatable,
        ));
        $reason = $event->state === SchedulerEventStateEnum::SkippedStale ? $event->skipped_reason : null;

        if (! in_array($reason, ['actor_inactive', 'actor_publish_permission_revoked'], true)) {
            return array_slice($people, 0, 1);
        }

        $planner = $event->actor;
        $other = array_find($people, static fn (Model $person): bool => ! $person->is($planner));

        return array_values(array_filter([$other, $reason === 'actor_inactive' ? null : $planner]));
    }

    /** The unique key of the delivery lets only one run tell somebody, also when two overlap. */
    private function claim(SchedulerEvent $event, Model $recipient): bool
    {
        $key = $recipient->getKey();

        return SchedulerDelivery::query()->firstOrCreate(
            ['dedupe_key' => $event->id . ':did-not-run'],
            [
                'scheduler_event_id' => $event->id,
                'state' => SchedulerDeliveryStateEnum::Sent,
                'recipient_type' => $recipient->getMorphClass(),
                'recipient_id' => is_numeric($key) ? (int) $key : 0,
                'sent_at' => CarbonImmutable::now(),
            ],
        )->wasRecentlyCreated;
    }

    private function describe(SchedulerEvent $event, Workspace $workspace): ScheduledEventFailureData
    {
        $isPublish = $event->event_type === SchedulerEventTypeEnum::Publish;
        $kind = $isPublish ? 'publish' : 'unpublish';
        $due = ($isPublish ? $workspace->publish_at : $workspace->unpublish_at) ?? $event->scheduled_for;

        return new ScheduledEventFailureData(
            title: $this->line($kind . '_title', ['workspace' => $workspace->name]),
            summary: $this->line($kind . '_summary', [
                'workspace' => $workspace->name,
                'time' => $due->setTimezone($event->display_timezone)->isoFormat('LLL') . ' (' . $event->display_timezone . ')',
            ]),
            reason: DescribeSchedulerFailureAction::run($event),
            nextStep: match (true) {
                $event->next_attempt_at !== null => $this->line($kind . '_retries'),
                $isPublish && $event->skipped_reason !== 'live_changed' => $this->line('publish_next', ['action' => $this->line('try_again')]),
                default => null,
            },
            linkLabel: $this->line($kind . '_link'),
            url: $this->url($isPublish, $workspace),
        );
    }

    private function url(bool $isPublish, Workspace $workspace): ?string
    {
        try {
            return $isPublish
                ? WorkspaceResource::getUrl('index', ['filters' => ['id' => ['value' => $workspace->id]]], panel: AdminPanelEntrypoint::panel())
                : ScheduledPublishingPage::getUrl(panel: AdminPanelEntrypoint::panel());
        } catch (Throwable) {
            return null;
        }
    }

    private function ring(Model $recipient, ScheduledEventFailureData $failure): void
    {
        try {
            $notifications = method_exists($recipient, 'notifications') ? $recipient->notifications() : null;

            // An application may have no notifications table, or people who do not use Laravel's Notifiable.
            if (! $notifications instanceof Relation
                || ! $recipient->getConnection()->getSchemaBuilder()->hasTable($notifications->getRelated()->getTable())) {
                return;
            }

            $bell = BellNotification::make()
                ->title(e($failure->title))
                ->body(e(trim($failure->reason . ' ' . $failure->nextStep)))
                ->icon('heroicon-o-exclamation-triangle')
                ->danger();

            if ($failure->url !== null) {
                $bell->actions([Action::make('open')->label($failure->linkLabel)->url($failure->url)->markAsRead()]);
            }

            // A savepoint of its own: PostgreSQL refuses every later query in an open transaction once one has failed.
            DB::transaction(static fn () => $bell->sendToDatabase($recipient));
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /** @param  array<string, string>  $replace */
    private function line(string $key, array $replace = []): string
    {
        return (string) __('capell-publishing-studio::scheduler.did_not_run.' . $key, $replace);
    }
}
