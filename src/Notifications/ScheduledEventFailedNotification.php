<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Notifications;

use Capell\PublishingStudio\Data\ScheduledEventFailureData;
use Capell\PublishingStudio\Support\EmailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person who scheduled a publish or an unpublish that it did not
 * happen, why, and what they can do. It is sent once for each schedule, not
 * once for each time the scheduler tries.
 */
final class ScheduledEventFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly ScheduledEventFailureData $failure) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = config('capell.publishing-studio.notifications.channels', ['mail']);

        return is_array($channels) ? array_values(array_filter($channels, is_string(...))) : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->level('error')
            ->subject($this->failure->title)
            ->line(EmailText::literal($this->failure->summary))
            ->line(EmailText::literal($this->failure->reason));

        if ($this->failure->nextStep !== null) {
            $message->line(EmailText::literal($this->failure->nextStep));
        }

        return $message->action($this->failure->linkLabel, $this->failure->url ?? config()->string('app.url', '/'));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->failure->toArray();
    }
}
