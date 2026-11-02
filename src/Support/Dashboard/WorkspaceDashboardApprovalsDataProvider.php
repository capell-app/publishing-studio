<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardApprovalsAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class WorkspaceDashboardApprovalsDataProvider implements DashboardApprovalsDataProvider
{
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
    {
        return BuildDashboardApprovalsAction::run($actor, $siteId, $limit, $language, $retainedPageIds);
    }
}
