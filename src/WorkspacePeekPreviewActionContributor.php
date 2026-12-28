<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\Core\Facades\CapellCore;
use Capell\PublishingStudio\Contracts\WorkspaceTableActionContributor;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\WorkspacePeekPreviewAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

final class WorkspacePeekPreviewActionContributor implements WorkspaceTableActionContributor
{
    /**
     * @return array<int, Action|ActionGroup>
     */
    public function actions(): array
    {
        // The modal belongs to Filament Peek, which a site may not have. Making the action
        // calls that package straight away, so the whole Workspaces screen failed without it.
        if (CapellCore::isPackageAvailable('capell-app/filament-peek') && CapellCore::isPackageInstalled('capell-app/filament-peek')) {
            return [
                WorkspacePeekPreviewAction::make(),
            ];
        }

        return [];
    }
}
