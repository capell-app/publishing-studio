<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Exceptions;

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\RecordKeys;
use Illuminate\Database\Eloquent\Model;

/**
 * Thrown when a draft could belong to more than one live record, because a
 * record copied by an older version shares the original's identity. Publishing
 * would have to guess which one to replace, so it stops.
 *
 * Extends {@see StaleWorkspaceException} so every publish entry point that
 * already refuses a stale workspace refuses this one the same way.
 */
final class IndistinguishableRecordsException extends StaleWorkspaceException
{
    public function __construct(Model $draft, int $liveCount)
    {
        parent::__construct(Workspace::query()->whereKey($draft->getAttribute('workspace_id'))->first(), 0);

        $name = $draft->getAttribute('name');

        $this->message = (string) __('capell-publishing-studio::workspace.indistinguishable_records', [
            'name' => is_string($name) && $name !== '' ? $name : class_basename($draft) . ' ' . RecordKeys::of($draft),
            'count' => $liveCount,
        ]);
    }
}
