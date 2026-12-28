<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PublishingStudioPageUrlCollisionDetector implements PageCollisionDetector
{
    public function detect(array $urls, ?int $resolvedSiteId): array
    {
        $hasWorkspaceId = Schema::hasColumn(TableName::resolve('page_urls'), 'workspace_id');

        foreach ($urls as $urlData) {
            $url = $urlData['url'];
            // The exported site ID belongs to the source install; the resolved one is this install's.
            $siteId = $resolvedSiteId ?? $urlData['site_id'];
            $languageId = $urlData['language_id'];

            $query = DB::table(TableName::resolve('page_urls'))
                ->where('url', $url)
                ->whereNull('deleted_at');

            if ($siteId !== null) {
                $query->where('site_id', $siteId);
            }

            if ($languageId !== null) {
                $query->where('language_id', $languageId);
            }

            // A discarded draft keeps its rows, but no longer claims their addresses. Publishing checks
            // addresses again, so a restored draft cannot take one that has gone live since.
            if ($hasWorkspaceId && (clone $query)->where('workspace_id', '!=', 0)->whereNotIn('workspace_id', Workspace::onlyTrashed()->select('id'))->exists()) {
                return [
                    PageReviewRow::COLLISION_URL_WORKSPACE,
                    [sprintf('URL "%s" is already claimed by another workspace.', $url)],
                    PageReviewRow::ACTION_SKIP,
                ];
            }

            $liveConflict = $hasWorkspaceId
                ? (clone $query)->where('workspace_id', 0)->exists()
                : $query->exists();

            if ($liveConflict) {
                return [
                    PageReviewRow::COLLISION_URL_LIVE,
                    [sprintf('URL "%s" already exists on a live page.', $url)],
                    PageReviewRow::ACTION_UPDATE,
                ];
            }
        }

        return [PageReviewRow::COLLISION_NONE, [], PageReviewRow::ACTION_CREATE];
    }
}
