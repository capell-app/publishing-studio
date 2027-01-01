<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\Pages\PageTableStatusData;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/** The status in the lists of pages and articles: a draft that was sent says so. Everything else is as it was. */
final readonly class WaitingForReviewStatus implements PageTableStatusResolver
{
    public function __construct(private PageTableStatusResolver $statuses) {}

    #[Override]
    public function modifyQuery(Builder $query): Builder
    {
        return $this->statuses->modifyQuery($query);
    }

    #[Override]
    public function resolve(Model&Pageable&Publishable $page): PageTableStatusData
    {
        if ($page->publishVisibilityState() !== PublishVisibilityStateEnum::draft || ! resolve(WaitingForReview::class)->includes($page)) {
            return $this->statuses->resolve($page);
        }

        $label = (string) __('capell-publishing-studio::approvals.waiting_status');

        return new PageTableStatusData(
            label: $label,
            shortLabel: $label,
            tooltip: (string) __('capell-publishing-studio::approvals.waiting_status_about'),
            color: 'warning',
            icon: Heroicon::OutlinedClock,
        );
    }
}
