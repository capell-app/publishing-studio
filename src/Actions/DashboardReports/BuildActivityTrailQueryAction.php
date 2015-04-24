<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\DashboardReports;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Action;
use Spatie\Activitylog\Models\Activity;

final class BuildActivityTrailQueryAction extends Action
{
    /**
     * @return Builder<Activity>
     */
    public function handle(): Builder
    {
        $actor = auth()->user();
        $page = new Page;
        $site = new Site;
        $workspace = new Workspace;

        // Global actors see every editorial subject, including activity whose
        // subject row was hard-deleted (the scoped subqueries cannot match it).
        if ($actor instanceof Authenticatable && SiteScope::isGlobalActor($actor)) {
            return Activity::query()
                ->whereIn('subject_type', [$page->getMorphClass(), $site->getMorphClass(), $workspace->getMorphClass()])
                ->whereIn('event', ['created', 'updated', 'deleted'])
                ->where('created_at', '>=', now()->subDays(30))->latest();
        }

        return Activity::query()
            ->where(function (Builder $query) use ($actor, $page, $site, $workspace): void {
                $query
                    ->where(function (Builder $query) use ($page): void {
                        $query
                            ->where('subject_type', $page->getMorphClass())
                            ->whereIn('subject_id', SiteScope::applyForCurrentActor(
                                Page::query()->withoutGlobalScopes(),
                                denyWhenMissingActor: true,
                            )->select($page->getKeyName()));
                    })
                    ->orWhere(function (Builder $query) use ($site): void {
                        $query
                            ->where('subject_type', $site->getMorphClass())
                            ->whereIn('subject_id', SiteScope::applyForCurrentActor(
                                Site::query()->withoutGlobalScopes(),
                                $site->getKeyName(),
                                denyWhenMissingActor: true,
                            )->select($site->getKeyName()));
                    })
                    ->orWhere(function (Builder $query) use ($actor, $workspace): void {
                        $query
                            ->where('subject_type', $workspace->getMorphClass())
                            ->whereIn('subject_id', WorkspaceAccess::scopeVisibleTo(
                                Workspace::query()->withoutGlobalScopes(),
                                $actor instanceof Authenticatable ? $actor : null,
                            )->select($workspace->getKeyName()));
                    });
            })
            ->whereIn('event', ['created', 'updated', 'deleted'])
            ->where('created_at', '>=', now()->subDays(30))->latest();
    }
}
