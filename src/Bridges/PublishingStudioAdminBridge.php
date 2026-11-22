<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Bridges;

use Capell\Admin\Contracts\Bridges\AdminBridge;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Filament\Widgets\Dashboard\MyWorkQueueFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\PublishingStudio\Extenders\PublishingStudioUserSchemaExtender;
use Capell\PublishingStudio\Filament\Pages\ActivityTrailPage;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceActivityFilamentWidget;

final class PublishingStudioAdminBridge implements AdminBridge
{
    public function isEnabled(AdminBridgeContextData $context): bool
    {
        return true;
    }

    public function register(AdminBridgeRegistrar $registrar, AdminBridgeContextData $context): void
    {
        $registrar->userResourceBridge(PublishingStudioUserSchemaExtender::class);
        $registrar->filamentDashboardWidget(MyWorkQueueFilamentWidget::class, DashboardEnum::Main);
        $registrar->filamentDashboardWidget(RecentlyPublishedFilamentWidget::class, DashboardEnum::Main);
        $registrar->filamentDashboardWidget(WorkspaceActivityFilamentWidget::class, DashboardEnum::Main);
        $registrar->resource(WorkspaceResource::class, group: 'Workspace');
        $registrar->resource(PreviewLinkResource::class, group: 'PreviewLink');

        $registrar->extensionPage($context->packageName, PublishingWorkflowPage::class);
        $registrar->extensionPage($context->packageName, ActivityTrailPage::class);
        $registrar->extensionPage($context->packageName, ScheduledPublishingPage::class);
        $registrar->extensionPage($context->packageName, StaleDraftsPage::class);
        $registrar->extensionPage($context->packageName, PageReviewQueuePage::class);
    }
}
