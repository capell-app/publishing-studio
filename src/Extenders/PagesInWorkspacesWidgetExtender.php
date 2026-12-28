<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Extenders;

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\PublishingStudio\Filament\Widgets\PagesInWorkspacesAlertWidget;
use Override;

final class PagesInWorkspacesWidgetExtender implements PageResourceWidgetExtender
{
    #[Override]
    public function getWidgets(): array
    {
        return [PagesInWorkspacesAlertWidget::class];
    }
}
