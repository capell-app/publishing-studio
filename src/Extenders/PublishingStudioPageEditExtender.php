<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Extenders;

use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\PublishingStudio\Filament\Resources\Pages\Actions\PublishPageAction;
use Capell\PublishingStudio\Filament\Resources\Pages\Actions\ResubmitForReviewAction;
use Capell\PublishingStudio\Filament\Resources\Pages\Actions\SaveAsDraftFormAction;
use Capell\PublishingStudio\Filament\Resources\Pages\Actions\SendBackPageAction;
use Capell\PublishingStudio\Filament\Widgets\PageAlertsFilamentWidget;
use Capell\PublishingStudio\Livewire\ApprovalNotice;
use Capell\PublishingStudio\Livewire\PageApprovalStatus;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Actions\Action;

class PublishingStudioPageEditExtender implements PageEditExtender
{
    /**
     * Publish and Resubmit show on a page's copy in a workspace only, and stay there while workspaces are off. Core puts
     * Send back first behind the arrow of its Publish button.
     *
     * @return array<int, Action>
     */
    public function getFormActions(): array
    {
        return [
            ...PublishingStudioSettings::workspacesEnabled() ? [SaveAsDraftFormAction::make()] : [],
            PublishPageAction::make(),
            SendBackPageAction::make(),
            ResubmitForReviewAction::make(),
        ];
    }

    /** @return array<int, mixed> */
    public function getHeaderWidgets(): array
    {
        return [
            PageAlertsFilamentWidget::class,
            ApprovalNotice::class,
            PageApprovalStatus::class,
        ];
    }
}
