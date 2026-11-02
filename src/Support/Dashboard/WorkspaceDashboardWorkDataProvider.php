<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardWorkDataProvider;
use Capell\Admin\Data\Dashboard\DashboardWorkData;
use Capell\PublishingStudio\Actions\Dashboard\BuildDashboardWorkAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class WorkspaceDashboardWorkDataProvider implements DashboardWorkDataProvider
{
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardWorkData
    {
        return BuildDashboardWorkAction::run($actor, $siteId, $limit, $language, $retainedPageIds);
    }
}
