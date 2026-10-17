<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Bridges;

use Capell\Core\Facades\CapellCore;
use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Illuminate\Contracts\Container\Container;

final class PublishingStudioFrontendAuthoringBridge
{
    public static function register(Container $container): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/frontend-authoring')) {
            return;
        }

        $container->singleton(EditableRegionApprovalWorkflow::class, PublishingStudioEditableRegionApprovalWorkflow::class);
    }
}
