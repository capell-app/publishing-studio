<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Notifications;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\EmailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Tells the person who scheduled a publish that it stopped because the live
 * site changed, and how to decide what happens next. Nobody is there to ask
 * when a schedule runs.
 */
final class ScheduledPublishConflictNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $changedNames  what changed on the live site, named for people
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly array $changedNames,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = config('capell.publishing-studio.notifications.channels', ['mail']);

        return is_array($channels) ? array_values(array_filter($channels, is_string(...))) : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->level('warning')
            ->subject((string) __('capell-publishing-studio::scheduler.notifications.publish_conflict_subject', [
                'workspace' => $this->workspace->name,
            ]))
            ->line(EmailText::literal((string) __('capell-publishing-studio::scheduler.notifications.publish_conflict_body', [
                'workspace' => $this->workspace->name,
                'names' => implode(', ', $this->changedNames),
            ])))
            // The buttons are named as the screen shows them.
            ->line((string) __('capell-publishing-studio::scheduler.notifications.publish_conflict_next', [
                'cancel' => __('capell-admin::workspace.actions.unschedule'),
                'publish' => __('capell-admin::workspace.actions.publish'),
            ]))
            ->action((string) __('capell-publishing-studio::scheduler.notifications.publish_conflict_cta'), $this->workspacesUrl());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'workspace_id' => $this->workspace->getKey(),
            'workspace_name' => $this->workspace->name,
            'changed' => $this->changedNames,
        ];
    }

    private function workspacesUrl(): string
    {
        try {
            return WorkspaceResource::getUrl('index', panel: AdminPanelEntrypoint::panel());
        } catch (Throwable) {
            return config()->string('app.url', '/');
        }
    }
}
