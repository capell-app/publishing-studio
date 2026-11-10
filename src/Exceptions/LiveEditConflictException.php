<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Thrown when publishing would overwrite live rows that were edited outside
 * the workspace after the workspace forked them. The editor must review each
 * conflict (keep the workspace version or take live) before publishing.
 *
 * Extends {@see StaleWorkspaceException} so every publish entry point that
 * already refuses a stale workspace refuses this one the same way.
 */
final class LiveEditConflictException extends StaleWorkspaceException
{
    /**
     * @param  array<class-string<Model>, list<string>>  $conflicts
     */
    public function __construct(
        Workspace $workspace,
        ?int $currentLiveVersionId,
        public readonly array $conflicts,
    ) {
        parent::__construct($workspace, (int) $currentLiveVersionId);

        $this->message = sprintf(
            'Workspace #%d "%s" would overwrite %d live record(s) changed after the workspace copied them. Review the conflicts before publishing.',
            $workspace->id,
            $workspace->name,
            array_sum(array_map(count(...), $conflicts)),
        );
    }
}
