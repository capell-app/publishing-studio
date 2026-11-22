<?php

declare(strict_types=1);

use Capell\Core\Events\Capabilities\PublishingWorkspaceTransitioned;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Event;

it('relays a workspace transition to Core with its states, actor and notes', function (): void {
    Event::fake([PublishingWorkspaceTransitioned::class]);
    $user = User::factory()->create();
    $workspace = Workspace::factory()->open()->create();

    $workspace->submitForApproval($user, 'Please review');

    Event::assertDispatched(PublishingWorkspaceTransitioned::class, fn (PublishingWorkspaceTransitioned $event): bool => $event->transition->workspaceId === $workspace->id
        && $event->transition->previousState === 'open'
        && $event->transition->newState === 'in_review'
        && $event->transition->transition === WorkspaceTransitionEnum::Submitted->value
        && $event->transition->actorId === $user->getAuthIdentifier()
        && $event->transition->notes === 'Please review');
});
