<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Review;

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The pages waiting for review on the sites the actor can reach, oldest
 * submission first. Pages on other sites never appear.
 */
final class BuildPageReviewQueueQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Builder<Page>
     */
    public function handle(?Authenticatable $actor): Builder
    {
        $page = new Page;

        $inReview = PageWorkflowState::query()
            ->where('status', PageWorkflowStatus::InReview->value);

        /** @var Builder<Page> $query */
        $query = SiteAccess::forActor($actor)->query(Page::class);

        return $query
            ->select($page->qualifyColumn('*'))
            ->whereIn($page->qualifyColumn('uuid'), (clone $inReview)->select('page_uuid'))
            ->addSelect([
                'review_submitted_at' => (clone $inReview)
                    ->select('submitted_at')
                    ->whereColumn('page_uuid', $page->qualifyColumn('uuid'))
                    ->limit(1),
            ])
            ->orderBy('review_submitted_at');
    }
}
