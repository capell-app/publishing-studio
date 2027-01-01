<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDefaultSiteStatsAction;
use Capell\Admin\Actions\Dashboard\ResolveDashboardPeriodWindowsAction;
use Capell\Admin\Data\Dashboard\SiteStatsData;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\LivePages;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Core's figures with the pages in workspaces added: all of them are pages, on the sites the signed-in person works on.
 *
 * @method static SiteStatsData run(string $period = 'last_30_days', ?int $siteId = null, bool $scoped = false)
 */
final class BuildSiteStatsAction
{
    use AsFake;
    use AsObject;

    /** @param int|null $siteId only this site; null is every site the person works on */
    public function handle(string $period = 'last_30_days', ?int $siteId = null, bool $scoped = false): SiteStatsData
    {
        $withoutWorkspaces = BuildDefaultSiteStatsAction::run($period, $siteId, $scoped);
        [$start, $end] = ResolveDashboardPeriodWindowsAction::run($period);

        return new SiteStatsData(
            workQueueCount: $withoutWorkspaces->workQueueCount + $this->countPagesIn(
                Workspace::query()->whereNotIn('status', [WorkspaceStatusEnum::Published->value, WorkspaceStatusEnum::Abandoned->value]),
                $siteId,
            ),
            publishedCount: LivePages::countPublishedBetween($start, $end, $siteId),
            sparklinePublished: $this->buildSparklinePublished($start, $end, $siteId),
            pendingCount: $withoutWorkspaces->pendingCount + $this->countPagesIn(Workspace::query()->stillScheduled(), $siteId),
            expiredCount: $withoutWorkspaces->expiredCount,
            totalPagesCount: $withoutWorkspaces->totalPagesCount,
            scoped: $scoped,
        );
    }

    /** @param Builder<Workspace> $workspaces */
    private function countPagesIn(Builder $workspaces, ?int $siteId): int
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows('viewAny', Workspace::class)) {
            return 0;
        }

        // Without the scopes of a page: those leave out everything that waits in a workspace.
        return SiteAccess::forActor($actor)->scope(Page::query()->withoutGlobalScopes())
            ->whereNull('deleted_at')
            ->whereIn('workspace_id', WorkspaceAccess::scopeVisibleTo($workspaces, $actor)->select('id'))
            ->when($siteId !== null, static fn (Builder $pages): Builder => $pages->where('site_id', $siteId))
            ->count();
    }

    /** @return list<int> */
    private function buildSparklinePublished(CarbonImmutable $start, CarbonImmutable $end, ?int $siteId): array
    {
        $bucketSeconds = max(1, (int) ($start->diffInSeconds($end) / 7));
        $points = [];

        for ($bucket = 0; $bucket < 7; $bucket++) {
            $points[] = LivePages::countPublishedBetween(
                $start->addSeconds($bucket * $bucketSeconds),
                $start->addSeconds(($bucket + 1) * $bucketSeconds),
                $siteId,
            );
        }

        return $points;
    }
}
