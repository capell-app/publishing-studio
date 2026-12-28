<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Concerns;

use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Override;

/** No menu names this screen while workspaces are off. */
trait HiddenWhileWorkspacesAreOff
{
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return PublishingStudioSettings::workspacesEnabled() && parent::shouldRegisterNavigation();
    }
}
