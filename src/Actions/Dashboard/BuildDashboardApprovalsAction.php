<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\Admin\Actions\Dashboard\ResolveDashboardSiteTimezoneAction;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Support\Dashboard\DashboardDeadline;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardUrl;
use Capell\PublishingStudio\Support\Dashboard\WorkspacePageLanguages;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildDashboardApprovalsAction
{
    use AsFake;
    use AsObject;

    /** @param list<int> $retainedPageIds */
    public function handle(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
    {
        if (! WorkspaceSchema::isReady() || ! Schema::hasTable((new WorkspaceApproval)->getTable())) {
            return new DashboardApprovalsData(false, false, false, 0, 0, null, []);
        }
        $items = [];
        $assigned = 0;
        $team = 0;
        $canReview = false;
        $hasReviewed = false;
        $seenWorkspaces = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $data = $evaluator->run($actor, $candidate, function () use ($actor, $candidate, $limit, $retainedPageIds, $language, &$seenWorkspaces): DashboardApprovalsData {
                return $this->handleSite($actor, $candidate, $limit <= 0 && $retainedPageIds === [] ? 0 : PHP_INT_MAX, $language, $seenWorkspaces);
            });
            $items = [...$items, ...$data->items];
            $assigned += $data->assignedReviewCount;
            $team += $data->teamReviewCount;
            $canReview = $canReview || $data->canReview;
            $hasReviewed = $hasReviewed || $data->hasReviewed;
        }
        usort($items, static fn (DashboardApprovalItemData $left, DashboardApprovalItemData $right): int => [
            DashboardDeadline::timestamp($left->deadline), $left->submittedAt ?? '', $left->pageId,
        ] <=> [
            DashboardDeadline::timestamp($right->deadline), $right->submittedAt ?? '', $right->pageId,
        ]);
        $visible = array_slice($items, 0, max(0, $limit));
        $seen = array_fill_keys(array_map(static fn (DashboardApprovalItemData $item): int => $item->pageId, $visible), true);
        foreach ($items as $item) {
            if (in_array($item->pageId, $retainedPageIds, true) && ! isset($seen[$item->pageId])) {
                $visible[] = $item;
            }
        }

        return new DashboardApprovalsData(
            true,
            $canReview,
            $hasReviewed,
            $assigned,
            $team,
            $canReview ? resolve(WorkspaceDashboardUrl::class)->queue($actor, $siteId, $language, ['review_assignment' => ['value' => 'shared']]) : null,
            $visible,
            $canReview ? resolve(WorkspaceDashboardUrl::class)->queue($actor, $siteId, $language, ['review_assignment' => ['value' => 'assigned']]) : null,
        );
    }

    /** @param array<int, true> $seenWorkspaces */
    private function handleSite(Authenticatable $actor, ?int $siteId, int $limit, ?string $language, array &$seenWorkspaces): DashboardApprovalsData
    {
        if (! WorkspaceSchema::isReady() || ! Schema::hasTable((new WorkspaceApproval)->getTable())) {
            return new DashboardApprovalsData(false, false, false, 0, 0, null, []);
        }

        if (! $actor instanceof Model
            || ! Gate::forUser($actor)->allows(PublishingStudioPermission::ApproveWorkspace->value)
            || ! Gate::forUser($actor)->allows('viewAny', Workspace::class)
            || ! Gate::forUser($actor)->allows('viewAny', Page::class)) {
            return new DashboardApprovalsData(true, false, false, 0, 0, null, []);
        }

        if ($limit <= 0) {
            return new DashboardApprovalsData(true, true, false, 0, 0, null, []);
        }

        $pagesQuery = Page::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId));

        $workspaces = WorkspaceAccess::scopeVisibleTo(Workspace::query(), $actor)
            ->where('status', WorkspaceStatusEnum::InReview)
            ->whereIn('id', (clone $pagesQuery)->select('workspace_id'))
            ->whereHas('reviewAssignments', function (Builder $query) use ($actor): void {
                $query->whereNull('decision')->where(function (Builder $query) use ($actor): void {
                    $query->where(function (Builder $query) use ($actor): void {
                        $query->where('reviewer_type', $actor->getMorphClass())
                            ->where('reviewer_id', $actor->getAuthIdentifier());
                    })->orWhere(function (Builder $query): void {
                        $query->whereNull('reviewer_type')->whereNull('reviewer_id');
                    });
                });
            })
            ->with(['creator', 'reviewAssignments'])
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get()->filter(fn (Workspace $workspace): bool => Gate::forUser($actor)->allows('view', $workspace)
                && Gate::forUser($actor)->allows('approve', $workspace))->keyBy('id');

        $actorId = $actor->getAuthIdentifier();
        if (! is_int($actorId) && ! is_string($actorId)) {
            return new DashboardApprovalsData(true, false, false, 0, 0, null, []);
        }
        $items = [];
        $assignedCount = 0;
        $teamCount = 0;

        $pages = (clone $pagesQuery)->whereIn('workspace_id', $workspaces->keys())
            ->with('site')->orderBy('id')->get()
            ->filter(fn (Page $page): bool => Gate::forUser($actor)->allows('view', $page));
        if ($language !== null) {
            $matching = resolve(WorkspacePageLanguages::class)->matchingAcrossWorkspaces($pages, $workspaces, $language);
            $pages = $pages->whereIn('id', $matching);
        }
        foreach ($pages as $page) {
            if (! $page->site instanceof Site) {
                continue;
            }
            if (! Gate::forUser($actor)->allows('view', $page)) {
                continue;
            }
            $workspace = $workspaces->get($page->workspace_id);
            if (! $workspace instanceof Workspace) {
                continue;
            }
            if (isset($seenWorkspaces[$workspace->id])) {
                continue;
            }
            $seenWorkspaces[$workspace->id] = true;
            $direct = $workspace->reviewAssignments->contains(
                fn (WorkspaceReviewAssignment $assignment): bool => $assignment->decision === null && $assignment->reviewer_type === $actor->getMorphClass()
                    && (string) $assignment->reviewer_id === (string) $actorId,
            );
            if (! $direct) {
                $teamCount++;

                continue;
            }
            $assignedCount++;
            $timezone = resolve(ResolveDashboardSiteTimezoneAction::class)->handle($page->site);
            $name = $workspace->creator?->getAttribute('name');
            $items[] = new DashboardApprovalItemData(
                pageId: $page->id,
                siteId: (int) $page->site_id,
                siteName: $page->site->name,
                title: $workspace->name,
                submitter: is_string($name) ? $name : (string) __('capell-publishing-studio::workspace.dashboard_unknown_submitter'),
                submittedAt: $workspace->submitted_at?->toIso8601String(),
                deadline: $workspace->publish_at?->setTimezone($timezone)->toIso8601String(),
                reviewUrl: WorkspaceResource::getUrl('compare', ['record' => $workspace, 'site_id' => $page->site_id]),
                timezone: $timezone,
            );
        }

        $hasReviewed = WorkspaceReviewAssignment::query()
            ->where('reviewer_type', $actor->getMorphClass())
            ->where('reviewer_id', $actor->getAuthIdentifier())
            ->whereNotNull('decision')->exists()
            || WorkspaceApproval::query()
                ->where('actionable_type', $actor->getMorphClass())
                ->where('actionable_id', $actor->getAuthIdentifier())
                ->whereIn('action', [
                    WorkspaceApprovalActionEnum::Approved,
                    WorkspaceApprovalActionEnum::Rejected,
                    WorkspaceApprovalActionEnum::ChangesRequested,
                ])->exists();

        usort($items, static fn (DashboardApprovalItemData $left, DashboardApprovalItemData $right): int => [
            DashboardDeadline::timestamp($left->deadline), $left->submittedAt ?? '', $left->pageId,
        ] <=> [
            DashboardDeadline::timestamp($right->deadline), $right->submittedAt ?? '', $right->pageId,
        ]);

        return new DashboardApprovalsData(
            available: true,
            canReview: true,
            hasReviewed: $hasReviewed,
            assignedReviewCount: $assignedCount,
            teamReviewCount: $teamCount,
            teamReviewUrl: WorkspaceResource::getUrl('index', [
                'tableFilters' => ['review_assignment' => ['value' => 'shared']],
            ]),
            items: array_slice($items, 0, max(0, $limit)),
            assignedReviewUrl: WorkspaceResource::getUrl('index', [
                'tableFilters' => ['review_assignment' => ['value' => 'assigned']],
            ]),
        );
    }
}
