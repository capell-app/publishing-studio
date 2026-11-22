<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Review;

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A page's current review status from Core's workflow read model. A page that
 * has never been submitted has no row and counts as a draft.
 */
final class ResolvePageReviewStatusAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page): PageWorkflowStatus
    {
        $state = PageWorkflowState::query()->where('page_uuid', $page->uuid)->first();

        return $state instanceof PageWorkflowState ? $state->status : PageWorkflowStatus::Draft;
    }
}
