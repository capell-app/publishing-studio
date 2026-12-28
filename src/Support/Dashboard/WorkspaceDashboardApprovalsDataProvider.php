<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Support\Dashboard\DashboardDeadline;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardApprovalsAction;
use Capell\PublishingStudio\Actions\Review\ListRecordsSentForReviewAction;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/**
 * What waits in workspaces, together with pages and articles sent for review outside one.
 */
final readonly class WorkspaceDashboardApprovalsDataProvider implements DashboardApprovalsDataProvider
{
    public function __construct(private ApprovalRequestsDataProvider $sent) {}

    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
    {
        if ($limit <= 0 && $retainedPageIds === []) {
            $workspaces = BuildDashboardApprovalsAction::run($actor, $siteId, $limit, $language);
            $sent = $this->sent->build($actor, $siteId, $limit, $language);

            return new DashboardApprovalsData(
                available: $workspaces->available || $sent->available,
                canReview: $workspaces->canReview || $sent->canReview,
                hasReviewed: $workspaces->hasReviewed,
                assignedReviewCount: 0,
                teamReviewCount: 0,
                teamReviewUrl: null,
                items: [],
            );
        }

        $sent = ListRecordsSentForReviewAction::run($actor, $siteId, $language);
        $workspaces = BuildDashboardApprovalsAction::run($actor, $siteId, $limit, $language, $retainedPageIds);
        $items = [...$workspaces->items, ...$sent];

        usort($items, static fn (DashboardApprovalItemData $left, DashboardApprovalItemData $right): int => [
            DashboardDeadline::timestamp($left->deadline), $left->submittedAt ?? '', $left->pageId,
        ] <=> [
            DashboardDeadline::timestamp($right->deadline), $right->submittedAt ?? '', $right->pageId,
        ]);

        return new DashboardApprovalsData(
            available: true,
            canReview: $workspaces->canReview || $sent !== [] || $this->sent->build($actor, $siteId, 0, $language)->canReview,
            hasReviewed: $workspaces->hasReviewed,
            assignedReviewCount: $workspaces->assignedReviewCount + count($sent),
            teamReviewCount: $workspaces->teamReviewCount,
            teamReviewUrl: $workspaces->teamReviewUrl,
            items: [
                ...array_slice($items, 0, max(0, $limit)),
                ...array_filter(array_slice($items, max(0, $limit)), static fn (DashboardApprovalItemData $item): bool => in_array($item->recordType, [null, Page::class], true)
                    && in_array($item->pageId, $retainedPageIds, true)),
            ],
            assignedReviewUrl: $workspaces->assignedReviewCount === 0 && PageReviewQueuePage::canAccess()
                ? PageReviewQueuePage::getUrl()
                : $workspaces->assignedReviewUrl,
        );
    }
}
