<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\ScopedSiteStatsDataProvider;
use Capell\Admin\Data\Dashboard\SiteStatsData;
use Capell\PublishingStudio\Actions\Dashboard\BuildSiteStatsAction;
use Override;

final class WorkspaceSiteStatsDataProvider implements ScopedSiteStatsDataProvider
{
    #[Override]
    public function build(string $period): SiteStatsData
    {
        return BuildSiteStatsAction::run($period);
    }

    #[Override]
    public function buildFor(string $period, ?int $siteId): SiteStatsData
    {
        return BuildSiteStatsAction::run($period, $siteId, true);
    }
}
