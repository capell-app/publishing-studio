<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Extenders;

use Capell\Admin\Contracts\Extenders\PageHeaderActionExtender;
use Capell\PublishingStudio\Filament\Actions\Review\ApprovePageReviewAction;
use Capell\PublishingStudio\Filament\Actions\Review\RequestPageReviewChangesAction;
use Capell\PublishingStudio\Filament\Actions\Review\SubmitPageForReviewAction;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Override;

class PageReviewHeaderActionExtender implements PageHeaderActionExtender
{
    #[Override]
    public function actions(): array
    {
        if (! PublishingStudioSettings::workspacesEnabled()) {
            return [];
        }

        return [
            SubmitPageForReviewAction::make(),
            ApprovePageReviewAction::make(),
            RequestPageReviewChangesAction::make(),
        ];
    }
}
