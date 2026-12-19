<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardApprovalsAction;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/** Adds a "Waiting for your review" tile for people who can approve workspaces. */
final class WorkspaceDashboardContentCountContributor implements DashboardContentCountContributor
{
    #[Override]
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        if (! PublishingStudioSettings::workspacesEnabled()) {
            return [];
        }

        // The approvals action builds every item for any limit above zero, and a limit of zero returns no counts, so one item is the least it can be asked for.
        $approvals = BuildDashboardApprovalsAction::run($actor, $siteId, 1);

        if (! $approvals->available || ! $approvals->canReview) {
            return [];
        }

        return [
            new DashboardContentCountData(
                key: 'awaiting-review',
                label: __('capell-publishing-studio::workspace.dashboard_tile_waiting_for_review'),
                count: $approvals->assignedReviewCount,
                url: $approvals->assignedReviewUrl,
                sort: 25,
            ),
        ];
    }
}
