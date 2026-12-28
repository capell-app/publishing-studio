<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Throwable;

/**
 * The screen from which the signed-in person can get on with a workspace, if they may open it.
 */
final readonly class WorkspaceWay
{
    private function __construct(
        public string $url,
        public string $label,
    ) {}

    public static function to(Workspace $workspace): ?self
    {
        try {
            return WorkspaceResource::canAccess() && auth()->user()?->can('view', $workspace) === true
                ? new self(WorkspaceResource::getUrl('compare', ['record' => $workspace->id]), (string) __('capell-publishing-studio::import.open_workspace'))
                : null;
        } catch (Throwable) {
            // A command or a queue can run without an admin panel. The words alone still say where to look.
            return null;
        }
    }
}
