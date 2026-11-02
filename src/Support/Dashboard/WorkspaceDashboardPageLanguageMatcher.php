<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardPageLanguageMatcher;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Override;

final class WorkspaceDashboardPageLanguageMatcher implements DashboardPageLanguageMatcher
{
    public function __construct(private readonly DashboardPageLanguageMatcher $base) {}

    #[Override]
    public function matches(Authenticatable $actor, Page $page, string $language): bool
    {
        if (! WorkspaceSchema::isReady()
            || ! array_key_exists('workspace_id', $page->getAttributes())
            || ! WorkspaceSchema::hasColumn((new Translation)->getTable(), 'workspace_id')
            || ! WorkspaceSchema::hasColumn((new Translation)->getTable(), 'shadowed_by_workspace_id')) {
            return $this->base->matches($actor, $page, $language);
        }
        if ((int) $page->workspace_id === 0) {
            return resolve(WorkspacePageLanguages::class)->matchesLive($page, $language);
        }
        $workspace = WorkspaceAccess::scopeVisibleTo(Workspace::query()->whereKey($page->workspace_id), $actor)->first();
        if (! $workspace instanceof Workspace
            || ! Gate::forUser($actor)->allows('viewAny', Workspace::class)
            || ! Gate::forUser($actor)->allows('view', $workspace)
            || ! Gate::forUser($actor)->allows('view', $page)) {
            return false;
        }

        return in_array($page->id, resolve(WorkspacePageLanguages::class)->matchingIds($workspace, new Collection([$page]), $language), true);
    }
}
