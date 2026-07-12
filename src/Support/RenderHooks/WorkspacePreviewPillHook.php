<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\RenderHooks;

use Capell\Frontend\Contracts\RenderHookExtensionInterface;
use Capell\Frontend\Data\RenderHookContext;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\Workspace;

final class WorkspacePreviewPillHook implements RenderHookExtensionInterface
{
    public function render(RenderHookContext $context): string
    {
        unset($context);

        $workspace = request()->attributes->get(ResolveWorkspaceContext::REQUEST_ATTRIBUTE);

        if (! $workspace instanceof Workspace) {
            return '';
        }

        return view('capell-publishing-studio::components.workspace-preview-pill', [
            'workspace' => $workspace,
        ])->render();
    }
}
