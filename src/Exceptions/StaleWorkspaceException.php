<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Models\Workspace;
use RuntimeException;

/**
 * Thrown when another release goes live while a publish or a rollback is
 * starting. Nothing was changed, and trying again starts from the new live
 * version.
 */
class StaleWorkspaceException extends RuntimeException
{
    public function __construct(
        public readonly ?Workspace $workspace,
        public readonly int $currentLiveVersionId,
    ) {
        $message = $workspace instanceof Workspace
            ? sprintf(
                'Nothing was published. Version %d went live while "%s" was being published. Publish it again.',
                $currentLiveVersionId,
                $workspace->name,
            )
            : (string) __('capell-publishing-studio::workspace.revisions.rollback_release_newer');

        parent::__construct($message);
    }
}
