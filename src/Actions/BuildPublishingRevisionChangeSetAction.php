<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Data\Activity\ActivityChangedFieldData;
use Capell\Admin\Data\Activity\ActivityChangeSetData;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Support\WorkspaceDiffPresenter;
use Carbon\CarbonInterface;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildPublishingRevisionChangeSetAction
{
    use AsFake;
    use AsObject;

    public function handle(PublishingRevision $revision): ActivityChangeSetData
    {
        $comparison = ComparePublishingRevisionAction::run($revision);
        $before = $revision->before_payload ?? [];
        $after = $revision->after_payload ?? [];
        $fields = [];
        $presenter = new WorkspaceDiffPresenter;

        foreach ($comparison['changes'] as $path => $change) {
            // Revision history retains editable metadata and its nested changes.
            if ($path !== 'meta' && $presenter->isInternalField($path)) {
                continue;
            }

            $fields[] = new ActivityChangedFieldData(
                path: $path,
                beforeValue: $change['before'],
                afterValue: $change['after'],
                status: $this->status($path, $before, $after),
                reversible: true,
            );
        }

        $actorLabel = $revision->actor?->getAttribute('name');

        return new ActivityChangeSetData(
            summary: (string) __('capell-publishing-studio::workspace.revisions.change_summary', [
                'version' => $revision->version,
            ]),
            resource: null,
            fields: $fields,
            actorLabel: is_string($actorLabel) && $actorLabel !== ''
                ? $actorLabel
                : (string) __('capell-publishing-studio::workspace.revisions.system_actor'),
            event: $revision->event_type->value,
            occurredAt: $revision->created_at instanceof CarbonInterface ? $revision->created_at : null,
            workspaceId: $revision->workspace_id,
            emptyMessage: $fields === []
                ? (string) __('capell-publishing-studio::workspace.revisions.no_changes')
                : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function status(string $path, array $before, array $after): string
    {
        if (! array_key_exists($path, $before)) {
            return 'created';
        }

        if (! array_key_exists($path, $after)) {
            return 'deleted';
        }

        return 'updated';
    }
}
