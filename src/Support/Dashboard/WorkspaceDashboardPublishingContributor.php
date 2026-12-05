<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardPageBlockersAction;
use Capell\Admin\Actions\Dashboard\ResolveDashboardSiteTimezoneAction;
use Capell\Admin\Contracts\Dashboard\DashboardPublishingHorizonContributor;
use Capell\Admin\Data\Dashboard\DashboardPublicationItemData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\PublishingStudio\Actions\BuildReleaseWorkspaceReadinessAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class WorkspaceDashboardPublishingContributor implements DashboardPublishingHorizonContributor
{
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, ?string $language): array
    {
        return $this->buildForHorizon($actor, $siteId, $language, 7);
    }

    #[Override]
    public function buildForHorizon(Authenticatable $actor, ?int $siteId, ?string $language, int $horizonDays): array
    {
        if (! WorkspaceSchema::isReady()) {
            return [];
        }

        $items = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $items = [...$items, ...$evaluator->run($actor, $candidate, fn (): array => $this->forSite($actor, $candidate, $language, $horizonDays))];
        }

        return $items;
    }

    /** @return list<DashboardPublicationItemData> */
    private function forSite(Authenticatable $actor, int $siteId, ?string $language, int $horizonDays): array
    {
        $items = [];
        $readiness = [];
        foreach (resolve(WorkspaceDashboardPages::class)->forSite($actor, $siteId, $language) as $entry) {
            $page = $entry['page'];
            $workspace = $entry['workspace'];
            if (! in_array($workspace->status, [WorkspaceStatusEnum::Open, WorkspaceStatusEnum::InReview, WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled], true)
                || $workspace->publish_at === null || $workspace->publish_at->isPast() || $workspace->publish_at->greaterThan(now()->addDays(max(1, min(365, $horizonDays)))) || $page->site === null) {
                continue;
            }

            $timezone = resolve(ResolveDashboardSiteTimezoneAction::class)->handle($page->site);
            $reasons = WorkspaceContext::runWith($workspace, fn (): array => resolve(BuildDashboardPageBlockersAction::class)->handle($page));
            $readiness[$workspace->id] ??= BuildReleaseWorkspaceReadinessAction::run($workspace, allowPendingReview: true, effectiveAt: $workspace->publish_at);
            if (! $readiness[$workspace->id]->wouldPublish) {
                $reasons[] = (string) __('capell-publishing-studio::workspace.dashboard_readiness_blocked');
            }

            $readinessLabel = null;
            if ($reasons === [] && in_array($workspace->status, [WorkspaceStatusEnum::Open, WorkspaceStatusEnum::InReview], true)) {
                $readinessLabel = $workspace->status === WorkspaceStatusEnum::Open
                    ? (string) __('capell-publishing-studio::workspace.dashboard_not_submitted')
                    : (string) __('capell-publishing-studio::workspace.dashboard_awaiting_review');
            }

            $items[] = new DashboardPublicationItemData(
                key: 'workspace-' . $workspace->id . '-page-' . $page->id,
                pageId: (int) $page->id,
                siteId: $siteId,
                siteName: $page->site->name,
                title: $page->name,
                scheduledAt: $workspace->publish_at->setTimezone($timezone)->toIso8601String(),
                timezone: $timezone,
                readiness: $reasons === [] ? 'ready' : 'blocked',
                reasons: $reasons,
                url: WorkspaceResource::getUrl('compare', ['record' => $workspace, 'site_id' => $siteId]),
                readinessLabel: $readinessLabel,
            );
        }

        return $items;
    }
}
