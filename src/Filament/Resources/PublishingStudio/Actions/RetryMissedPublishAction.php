<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\PublishingStudio\Actions\DescribeSchedulerFailureAction;
use Capell\PublishingStudio\Actions\RetryMissedPublishAction as RetryMissedPublish;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
use Override;

/** Publishes a workspace now that did not go live when it was due. */
class RetryMissedPublishAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::scheduler.did_not_run.try_again'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('primary')
            ->authorize('publish')
            ->requiresConfirmation()
            ->modalHeading(fn (Workspace $record): string => (string) __('capell-publishing-studio::scheduler.did_not_run.try_again_heading', ['workspace' => $record->name]))
            ->modalDescription(fn (Workspace $record): string => DescribeSchedulerFailureAction::run($record->latestPublishEvent)
                . ' ' . __('capell-publishing-studio::scheduler.did_not_run.try_again_description'))
            ->modalSubmitActionLabel(__('capell-publishing-studio::scheduler.did_not_run.try_again'))
            ->visible(fn (Workspace $record): bool => $record->didNotGoLive())
            ->action(function (Workspace $record): void {
                $user = Auth::user();

                if ($user instanceof AuthenticatedUser) {
                    $this->say(RetryMissedPublish::run($record, $user));
                }
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'retryMissedPublish';
    }

    private function say(?SchedulerEvent $event): void
    {
        $notification = Notification::make();

        match ($event?->state) {
            SchedulerEventStateEnum::Executed => $notification
                ->title(__('capell-admin::workspace.notifications.published'))
                ->success(),
            // Executing: the scheduler took it up at the same moment and is publishing it now.
            SchedulerEventStateEnum::Executing, SchedulerEventStateEnum::SkippedReleaseWindow, SchedulerEventStateEnum::SkippedEmbargo => $notification
                ->title(__('capell-publishing-studio::scheduler.did_not_run.still_waiting'))
                ->body($event->state->getLabel())
                ->warning()
                ->persistent(),
            null => $notification
                ->title(__('capell-publishing-studio::scheduler.did_not_run.nothing_to_retry'))
                ->warning(),
            default => $notification
                ->title(__('capell-publishing-studio::scheduler.did_not_run.label'))
                ->body(e(DescribeSchedulerFailureAction::run($event)))
                ->danger()
                ->persistent(),
        };

        $notification->send();
    }
}
