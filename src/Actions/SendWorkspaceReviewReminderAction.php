<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\SchedulerDeliveryStateEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\SchedulerDelivery;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\WorkspaceReviewReminderNotification;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class SendWorkspaceReviewReminderAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerEvent $event): int
    {
        $workspace = $event->workspace;

        if ($workspace === null || $workspace->status !== WorkspaceStatusEnum::InReview) {
            return 0;
        }

        $sentCount = 0;

        // The reminder goes to everyone who may still sign this review round off.
        $this->pendingReviewers($workspace)
            ->each(function (Model $recipient) use ($event, $workspace, &$sentCount): void {
                $recipientId = $recipient->getKey();

                if (! is_int($recipientId) && ! is_string($recipientId)) {
                    return;
                }

                $delivery = SchedulerDelivery::query()->firstOrCreate(
                    [
                        'dedupe_key' => implode(':', [
                            (string) $event->id,
                            $recipient->getMorphClass(),
                            (string) $recipientId,
                        ]),
                    ],
                    [
                        'scheduler_event_id' => $event->id,
                        'state' => SchedulerDeliveryStateEnum::Pending,
                        'recipient_type' => $recipient->getMorphClass(),
                        'recipient_id' => (int) $recipientId,
                    ],
                );

                if ($delivery->state === SchedulerDeliveryStateEnum::Sent) {
                    return;
                }

                try {
                    Notification::send($recipient, new WorkspaceReviewReminderNotification($workspace));
                    $delivery->state = SchedulerDeliveryStateEnum::Sent;
                    $delivery->sent_at = CarbonImmutable::now();
                    $delivery->failure_message = null;
                    $delivery->save();
                    $sentCount++;
                } catch (Throwable $throwable) {
                    $delivery->state = SchedulerDeliveryStateEnum::Failed;
                    $delivery->failed_at = CarbonImmutable::now();
                    $delivery->failure_message = mb_substr($throwable->getMessage(), 0, 1000);
                    $delivery->save();

                    report($throwable);
                }
            });

        return $sentCount;
    }

    /**
     * @return Collection<int, Authenticatable&Model>
     */
    private function pendingReviewers(Workspace $workspace): Collection
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_subclass_of($userModel, Model::class) || ! method_exists($userModel, 'scopePermission')) {
            return collect();
        }

        $query = $userModel::query();
        $query->scopes(['permission' => [PublishingStudioPermission::ApproveWorkspace->value]]);

        $reviewers = [];

        foreach ($query->get() as $user) {
            if ($user instanceof Model && $user instanceof Authenticatable
                && ! $workspace->hasApprovedCurrentRound($user)
                && WorkspaceApprovers::mayApprove($user, $workspace)) {
                $reviewers[] = $user;
            }
        }

        return collect($reviewers);
    }
}
