<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DraftsSentForReview;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\WaitingForReview;
use Override;

/** "Your work" on the Dashboard: which of the person's drafts were sent for review. */
final class DraftsWaitingForReview implements DraftsSentForReview
{
    #[Override]
    public function waitingAmong(array $pages): array
    {
        $waiting = resolve(WaitingForReview::class);

        return array_values(array_map(
            RecordKeys::of(...),
            array_filter($pages, $waiting->includes(...)),
        ));
    }
}
