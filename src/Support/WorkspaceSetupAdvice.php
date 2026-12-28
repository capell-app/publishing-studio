<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Models\Workspace;

/** What to say before a workspace goes live whose pages still show the advice guided setup wrote for the owner. */
final class WorkspaceSetupAdvice
{
    /** Quotes the advice of a single page, and names the pages when the workspace holds several. */
    public static function warning(Workspace $workspace): ?string
    {
        // The words of a staged page are read only while its workspace is the active one.
        return $workspace->runInContext(static function () use ($workspace): ?string {
            $pages = Page::query()->where('workspace_id', $workspace->getKey())->get();

            return $pages->count() === 1
                ? SetupAdviceWarning::for($pages->first())
                : SetupAdviceWarning::forMany($pages);
        });
    }
}
