<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Extenders;

use Capell\Admin\Contracts\Extenders\PageHeaderActionExtender;
use Capell\PublishingStudio\Filament\Actions\Review\ApprovePageReviewAction;
use Capell\PublishingStudio\Filament\Actions\Review\RequestPageReviewChangesAction;
use Capell\PublishingStudio\Filament\Actions\Review\SubmitPageForReviewAction;
use Capell\PublishingStudio\Support\SiteApprovals;
use Override;

/** The review of a page's copy in a workspace. Any other page or article is sent and decided as {@see SiteApprovals} says. */
class PageReviewHeaderActionExtender implements PageHeaderActionExtender
{
    #[Override]
    public function actions(): array
    {
        return [
            SubmitPageForReviewAction::make(),
            ApprovePageReviewAction::make(),
            RequestPageReviewChangesAction::make(),
        ];
    }
}
