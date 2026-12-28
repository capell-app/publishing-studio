<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\PublishingStudio\Actions\Approvals\SendForReviewAction;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Override;

/** Tells the editors of a page whether its site works with approvals, and takes what they send for review. */
final class SiteApprovals implements PageApprovals
{
    #[Override]
    public function areOnFor(Model $record): bool
    {
        $siteId = $record->getAttributes()['site_id'] ?? null;

        return is_numeric($siteId) && PublishingStudioSettings::approvalsOn((int) $siteId) && ReviewableRecords::includes($record);
    }

    #[Override]
    public function sendForReview(Model $record, Authenticatable $sender): void
    {
        SendForReviewAction::run($record, $sender);
    }
}
