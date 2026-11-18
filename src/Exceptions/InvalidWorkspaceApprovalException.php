<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Models\Workspace;
use RuntimeException;

/**
 * An approval that would not be a fresh, independent sign-off of the content
 * currently under review: the workspace is not in review, the approver already
 * signed off this round, or the caller named a level out of turn.
 */
class InvalidWorkspaceApprovalException extends RuntimeException
{
    public static function notInReview(Workspace $workspace): self
    {
        return new self(sprintf(
            'Workspace #%d cannot be approved while it is %s; it must be submitted for review first.',
            $workspace->id,
            $workspace->status->value,
        ));
    }

    public static function alreadyApprovedThisRound(Workspace $workspace): self
    {
        return new self(sprintf(
            'This approver has already signed off workspace #%d in the current review round; another reviewer must give the next level.',
            $workspace->id,
        ));
    }

    public static function levelOutOfTurn(Workspace $workspace, int $requestedLevel, int $nextLevel): self
    {
        return new self(sprintf(
            'Workspace #%d is waiting for approval level %d in the current review round, not level %d.',
            $workspace->id,
            $nextLevel,
            $requestedLevel,
        ));
    }
}
