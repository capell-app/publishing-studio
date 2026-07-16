<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Exceptions\ScheduledPublishAuthorizationException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ReauthorizeScheduledPublishAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerEvent $event, Workspace $workspace): void
    {
        if ($event->actor_type === null || $event->actor_id === null) {
            return;
        }

        $actor = $event->actor;

        if (! $actor instanceof Authenticatable) {
            throw new ScheduledPublishAuthorizationException('actor_missing');
        }

        $this->assertActorIsActive($actor);

        if (! Gate::forUser($actor)->allows('publish', $workspace)) {
            throw new ScheduledPublishAuthorizationException('actor_publish_permission_revoked');
        }
    }

    private function assertActorIsActive(Authenticatable $actor): void
    {
        if (method_exists($actor, 'isActive') && $actor->isActive() !== true) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }

        if (! $actor instanceof Model) {
            return;
        }

        $attributes = $actor->getAttributes();

        foreach (['is_active', 'active'] as $attribute) {
            if (array_key_exists($attribute, $attributes) && $attributes[$attribute] === false) {
                throw new ScheduledPublishAuthorizationException('actor_inactive');
            }
        }

        if (($attributes['disabled_at'] ?? null) !== null || ($attributes['deactivated_at'] ?? null) !== null) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }

        $status = $attributes['status'] ?? null;
        if (is_string($status) && in_array(mb_strtolower($status), ['disabled', 'inactive', 'suspended', 'blocked'], true)) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }
    }
}
