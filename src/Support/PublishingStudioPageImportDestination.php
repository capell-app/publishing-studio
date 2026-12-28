<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\MigrationAssistant\Contracts\PageImportDestination;
use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Override;

/** Tells whoever imported in which workspace their pages wait, how to open it and what it takes to publish it. */
final class PublishingStudioPageImportDestination implements PageImportDestination
{
    /** While workspaces are off nothing in the admin names one, so an import must not leave pages in one. */
    #[Override]
    public function keepsImportsApart(): bool
    {
        return PublishingStudioSettings::workspacesEnabled();
    }

    #[Override]
    public function describe(ImportSession $session, int $pages): ?ImportDestinationData
    {
        $workspaceId = $session->targetContextId();

        if ($workspaceId === null) {
            return null;
        }

        $workspace = Workspace::query()->withTrashed()->find($workspaceId);

        if (! $workspace instanceof Workspace || $workspace->trashed() || $workspace->status === WorkspaceStatusEnum::Abandoned) {
            return new ImportDestinationData((string) __('capell-publishing-studio::import.discarded', [
                'workspace' => $workspace->name ?? $session->target_label ?? '#' . $workspaceId,
            ]));
        }

        if ($workspace->status === WorkspaceStatusEnum::Published) {
            return new ImportDestinationData((string) __('capell-publishing-studio::import.published', ['workspace' => $workspace->name]));
        }

        if ($pages === 0) {
            return new ImportDestinationData((string) __('migration-assistant::imports.destination.gone'));
        }

        $way = WorkspaceWay::to($workspace);

        return new ImportDestinationData(
            message: (string) __('capell-publishing-studio::import.' . ($workspace->status === WorkspaceStatusEnum::Open ? 'waiting' : 'under_way'), [
                'workspace' => $workspace->name,
                'pages' => $pages,
                'approvals' => $workspace->requiredApprovalLevels(),
                'status' => $workspace->statusLabel(),
            ]),
            url: $way?->url,
            urlLabel: $way?->label,
        );
    }
}
