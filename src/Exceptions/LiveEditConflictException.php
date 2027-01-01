<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Actions\DescribeLiveEditConflictsAction;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Override;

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
     * @param  array<class-string<Model>, array<string, list<string>>>  $differences  what differs, where that is known
     */
    public function __construct(
        Workspace $workspace,
        ?int $currentLiveVersionId,
        public readonly array $conflicts,
        public readonly array $differences = [],
    ) {
        parent::__construct($workspace, (int) $currentLiveVersionId);

        $count = array_sum(array_map(count(...), $conflicts));

        $this->message = trans_choice('capell-publishing-studio::workspace.live_edit_conflict.blocked', $count, [
            'count' => $count,
            'names' => implode(', ', DescribeLiveEditConflictsAction::run($conflicts, $differences)),
            'workspace' => $workspace->name,
        ]);
    }

    #[Override]
    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
