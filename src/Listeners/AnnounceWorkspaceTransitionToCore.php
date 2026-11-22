<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Listeners;

use Capell\Core\Data\Capabilities\PublishingWorkspaceTransitionData;
use Capell\Core\Events\Capabilities\PublishingWorkspaceTransitioned;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Carbon\CarbonImmutable;

/**
 * Relays every workspace transition as Core's PublishingWorkspaceTransitioned event,
 * so other packages react to editorial changes without naming Publishing Studio classes.
 * Workspaces span sites, so the Core event carries no site.
 */
final class AnnounceWorkspaceTransitionToCore
{
    public function handle(WorkspaceStateChanged $event): void
    {
        $actorId = $event->actor?->getAuthIdentifier();

        event(new PublishingWorkspaceTransitioned(new PublishingWorkspaceTransitionData(
            workspaceId: $event->workspace->id,
            previousState: $event->previousStatus->value,
            newState: $event->newStatus->value,
            transition: $event->transition,
            transitionedAt: CarbonImmutable::now(),
            actorId: is_int($actorId) || is_string($actorId) ? $actorId : null,
            notes: $event->notes,
        )));
    }
}
