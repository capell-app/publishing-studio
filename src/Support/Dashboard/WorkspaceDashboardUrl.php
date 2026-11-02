<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Illuminate\Contracts\Auth\Authenticatable;

final class WorkspaceDashboardUrl
{
    public static function withSite(?string $url, int $siteId): ?string
    {
        if ($url === null) {
            return null;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['site_id' => $siteId]);
    }

    /** @param array<string, array<string, mixed>> $filters */
    public function queue(Authenticatable $actor, ?int $siteId, ?string $language, array $filters): ?string
    {
        $evaluator = resolve(DashboardSiteEvaluator::class);
        $sites = $evaluator->siteIds($actor, $siteId);
        if ($siteId !== null && $sites === []) {
            return null;
        }
        if ($siteId === null && ! SiteAccess::forActor($actor, acrossAssignedSites: true)->isGlobal()) {
            if (count($sites) !== 1) {
                return null;
            }
            $siteId = $sites[0];
        }
        $filters['dashboard_scope'] = ['site_id' => $siteId, 'language' => $language];
        $parameters = ['tableFilters' => $filters];
        if ($siteId !== null) {
            $parameters['site_id'] = $siteId;
        }

        return WorkspaceResource::getUrl('index', $parameters);
    }
}
