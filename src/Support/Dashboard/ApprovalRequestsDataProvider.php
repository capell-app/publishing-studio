<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Support\Dashboard\PageReviewApprovalsDataProvider;
use Capell\PublishingStudio\Actions\Review\ListRecordsSentForReviewAction;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/** What was sent for review, for the people who may publish it. Without approvals on any site only what still waits shows. */
final readonly class ApprovalRequestsDataProvider implements DashboardApprovalsDataProvider
{
    public function __construct(private PageReviewApprovalsDataProvider $publishers) {}

    /** @param list<int> $retainedPageIds */
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
    {
        $items = ListRecordsSentForReviewAction::run($actor, $siteId, $language);
        $sites = PublishingStudioSettings::sitesWithApprovals();
        $isUsed = $items !== [] || ($siteId === null ? $sites !== [] : in_array($siteId, $sites, true));

        return new DashboardApprovalsData(
            available: $isUsed,
            canReview: $items !== [] || ($isUsed && $this->publishers->build($actor, $siteId, 0)->canReview),
            hasReviewed: false,
            assignedReviewCount: count($items),
            teamReviewCount: 0,
            teamReviewUrl: null,
            items: [
                ...array_slice($items, 0, max(0, $limit)),
                ...array_filter(array_slice($items, max(0, $limit)), static fn (DashboardApprovalItemData $item): bool => in_array($item->pageId, $retainedPageIds, true)),
            ],
        );
    }
}
