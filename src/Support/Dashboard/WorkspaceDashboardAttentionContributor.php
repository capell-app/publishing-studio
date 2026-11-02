<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardAttentionContributor;
use Capell\Admin\Data\Dashboard\DashboardAttentionItemData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;
use Override;

final class WorkspaceDashboardAttentionContributor implements DashboardAttentionContributor
{
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, ?string $language): array
    {
        if (! WorkspaceSchema::isReady()) {
            return [];
        }
        $items = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $items = [...$items, ...$evaluator->run($actor, $candidate, fn (): array => $this->forSite($actor, $candidate, $language))];
        }

        return $items;
    }

    /** @return list<DashboardAttentionItemData> */
    private function forSite(Authenticatable $actor, int $siteId, ?string $language): array
    {
        $items = [];
        $entries = resolve(WorkspaceDashboardPages::class)->forSite($actor, $siteId, null);
        $workspaceIds = array_values(array_unique(array_map(static fn (array $entry): int => $entry['workspace']->id, $entries)));
        $failedEvents = Schema::hasTable((new SchedulerEvent)->getTable())
            ? SchedulerEvent::query()->whereIn('workspace_id', $workspaceIds)
                ->where('event_type', SchedulerEventTypeEnum::Publish->value)
                ->where('state', SchedulerEventStateEnum::Failed->value)->get()->groupBy('workspace_id')
            : collect();
        foreach ($entries as $entry) {
            $page = $entry['page'];
            if ($page->site === null) {
                continue;
            }
            $workspace = $entry['workspace'];
            $overdue = $workspace->status === WorkspaceStatusEnum::InReview && $workspace->publish_at !== null && $workspace->publish_at->isPast();
            $failed = $workspace->publish_at !== null && $workspace->status !== WorkspaceStatusEnum::Published
                && $failedEvents->get($workspace->id, collect())->contains(
                    fn (SchedulerEvent $event): bool => $event->scheduled_for->equalTo($workspace->publish_at),
                );
            foreach (['missed_review' => $overdue, 'publish_failed' => $failed] as $reason => $present) {
                if (! $present) {
                    continue;
                }
                $items[] = new DashboardAttentionItemData(
                    key: 'workspace-' . $workspace->id . '-' . $page->id . '-' . $reason,
                    fingerprint: hash('sha256', $workspace->id . ':' . $page->id . ':' . $reason . ':' . ($workspace->publish_at?->toIso8601String() ?? '')),
                    urgent: true,
                    title: $page->name,
                    siteId: $siteId,
                    siteName: $page->site->name,
                    description: (string) __('capell-publishing-studio::workspace.dashboard_' . $reason),
                    reasons: [],
                    url: WorkspaceResource::getUrl('compare', ['record' => $workspace, 'site_id' => $siteId]),
                    deadline: $workspace->publish_at?->toIso8601String(),
                    pageId: (int) $page->id,
                );
            }
        }

        foreach (resolve(WorkspaceDashboardPublishingContributor::class)->build($actor, $siteId, $language) as $publication) {
            if ($publication->readiness !== 'blocked') {
                continue;
            }
            $items[] = new DashboardAttentionItemData(
                key: 'workspace-readiness-' . $publication->key,
                fingerprint: hash('sha256', json_encode([$publication->reasons, $publication->scheduledAt], JSON_THROW_ON_ERROR)),
                urgent: false,
                title: $publication->title,
                siteId: $publication->siteId,
                siteName: $publication->siteName,
                description: (string) __('capell-publishing-studio::workspace.dashboard_readiness_blocked'),
                reasons: $publication->reasons,
                url: $publication->url,
                deadline: $publication->scheduledAt,
                pageId: $publication->pageId,
            );
        }

        return $items;
    }
}
