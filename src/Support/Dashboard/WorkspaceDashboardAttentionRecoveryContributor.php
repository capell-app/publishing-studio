<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardPageBlockersAction;
use Capell\Admin\Contracts\Dashboard\DashboardAttentionContributor;
use Capell\Admin\Contracts\Dashboard\DashboardAttentionRecoveryContributor;
use Capell\Admin\Data\Dashboard\DashboardAttentionRecoveryCandidateData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\PublishingStudio\Actions\BuildReleaseWorkspaceReadinessAction;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Override;

final class WorkspaceDashboardAttentionRecoveryContributor implements DashboardAttentionContributor, DashboardAttentionRecoveryContributor
{
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, ?string $language): array
    {
        return resolve(WorkspaceDashboardAttentionContributor::class)->build($actor, $siteId, $language);
    }

    #[Override]
    public function canViewHistory(Authenticatable $actor, DashboardAttentionRecoveryCandidateData $candidate): bool
    {
        $workspaceId = $this->workspaceId($candidate);
        if (! WorkspaceSchema::isReady() || $workspaceId === null) {
            return false;
        }

        return resolve(DashboardSiteEvaluator::class)->allows($actor, $candidate->siteId, function () use ($actor, $candidate, $workspaceId): bool {
            foreach (resolve(WorkspaceDashboardPages::class)->forSite($actor, $candidate->siteId, $candidate->language, $candidate->pageId) as $entry) {
                if ($entry['workspace']->id === $workspaceId) {
                    return true;
                }
            }

            return $this->publishedEvidence($actor, $candidate, $workspaceId);
        });
    }

    #[Override]
    public function isRecovered(Authenticatable $actor, DashboardAttentionRecoveryCandidateData $candidate): bool
    {
        if (! WorkspaceSchema::isReady() || $candidate->pageId === null) {
            return false;
        }
        $readiness = preg_match('/^workspace-readiness-workspace-(\d+)-page-(\d+)$/', $candidate->key, $matches) === 1;
        if (! $readiness) {
            if (preg_match('/^workspace-(\d+)-(\d+)-(missed_review|publish_failed)$/', $candidate->key, $matches) !== 1) {
                return false;
            }
        }
        if ((int) $matches[2] !== $candidate->pageId) {
            return false;
        }
        $workspaceId = (int) $matches[1];
        $reason = $readiness ? 'readiness' : $matches[3];

        return resolve(DashboardSiteEvaluator::class)->allows($actor, $candidate->siteId, function () use ($actor, $candidate, $workspaceId, $reason): bool {
            if ($this->publishedEvidence($actor, $candidate, $workspaceId)) {
                return true;
            }
            foreach (resolve(WorkspaceDashboardPages::class)->forSite($actor, $candidate->siteId, $candidate->language, $candidate->pageId) as $entry) {
                $page = $entry['page'];
                $workspace = $entry['workspace'];
                if ($page->id !== $candidate->pageId || $workspace->id !== $workspaceId) {
                    continue;
                }
                if ($reason === 'missed_review') {
                    return in_array($workspace->status, [WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled], true)
                        || ($workspace->status === WorkspaceStatusEnum::InReview && $workspace->publish_at?->isFuture() === true);
                }
                if ($reason === 'readiness') {
                    return $workspace->publish_at?->isFuture() === true
                        && WorkspaceContext::runWith($workspace, fn (): bool => resolve(BuildDashboardPageBlockersAction::class)->handle($page) === []
                            && BuildReleaseWorkspaceReadinessAction::run($workspace, allowPendingReview: true, effectiveAt: $workspace->publish_at)->wouldPublish);
                }
                if (! Schema::hasTable((new SchedulerEvent)->getTable())) {
                    return false;
                }
                foreach (SchedulerEvent::query()->where('workspace_id', $workspaceId)->where('site_id', $candidate->siteId)
                    ->where('event_type', SchedulerEventTypeEnum::Publish->value)->where('state', SchedulerEventStateEnum::Executed->value)->cursor() as $event) {
                    if ($candidate->fingerprint === hash('sha256', $workspaceId . ':' . $page->id . ':publish_failed:' . $event->scheduled_for->toIso8601String())) {
                        return true;
                    }
                }

                return false;
            }

            return false;
        });
    }

    private function workspaceId(DashboardAttentionRecoveryCandidateData $candidate): ?int
    {
        if ($candidate->pageId === null || (preg_match('/^workspace-readiness-workspace-(\d+)-page-(\d+)$/', $candidate->key, $matches) !== 1
            && preg_match('/^workspace-(\d+)-(\d+)-(?:missed_review|publish_failed)$/', $candidate->key, $matches) !== 1)
            || (int) $matches[2] !== $candidate->pageId) {
            return null;
        }

        return (int) $matches[1];
    }

    private function publishedEvidence(Authenticatable $actor, DashboardAttentionRecoveryCandidateData $candidate, int $workspaceId): bool
    {
        $history = resolve(WorkspaceDashboardHistoryAccess::class);
        if (! WorkspaceSchema::hasTable((new PublishingRevision)->getTable()) || ! $history->allows($actor)
            || ! Gate::forUser($actor)->allows('viewAny', Page::class)) {
            return false;
        }
        $pages = SiteAccess::forActor($actor)->scope(Page::query()->withoutGlobalScopes())
            ->whereNull('deleted_at')->where('workspace_id', 0)->where('site_id', $candidate->siteId);
        if ($candidate->pageUuid !== null) {
            $pages->where('uuid', $candidate->pageUuid);
        } else {
            $pages->whereKey($candidate->pageId);
        }
        $entry = $history->entries($actor, $candidate->siteId, $pages, [$workspaceId])[$workspaceId] ?? null;
        $page = $entry['pages'][$candidate->pageId] ?? null;

        return $page instanceof Page && (int) $page->site_id === $candidate->siteId
            && ($candidate->pageUuid === null || $page->uuid === $candidate->pageUuid);
    }
}
