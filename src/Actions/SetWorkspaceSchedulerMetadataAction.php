<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetWorkspaceSchedulerMetadataAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array{unpublish_at?: CarbonInterface|string|null, embargo_until?: CarbonInterface|string|null, review_reminder_at?: CarbonInterface|string|null}  $metadata
     */
    public function handle(Workspace $workspace, array $metadata, ?Authenticatable $actor = null): Workspace
    {
        $updatedWorkspace = DB::transaction(function () use ($workspace, $metadata, $actor): Workspace {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();
            // The publish date is not changed here. When it was missed, the end date must still be open to change.
            $validated = ValidateWorkspaceSchedulerMetadataAction::run($lockedWorkspace, $metadata, allowPastPublish: true);
            $explicitEventTypes = [];

            foreach ([
                'unpublish_at' => $validated->unpublishAt,
                'embargo_until' => $validated->embargoUntil,
                'review_reminder_at' => $validated->reviewReminderAt,
            ] as $field => $value) {
                if (! array_key_exists($field, $metadata)) {
                    continue;
                }

                $lockedWorkspace->setAttribute($field, $value);
                $explicitEventTypes[] = match ($field) {
                    'unpublish_at' => SchedulerEventTypeEnum::Unpublish,
                    'embargo_until' => SchedulerEventTypeEnum::Embargo,
                    'review_reminder_at' => SchedulerEventTypeEnum::ReviewReminder,
                };
            }

            $lockedWorkspace->save();

            SyncWorkspaceSchedulerEventsAction::run($lockedWorkspace, $validated, $actor, $explicitEventTypes);

            return $lockedWorkspace->refresh();
        });

        $workspace->setRawAttributes($updatedWorkspace->getAttributes(), true);

        return $workspace;
    }
}
