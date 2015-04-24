<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Rollback;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RollbackPublishingReleaseAction
{
    use AsFake;
    use AsObject;

    public function handle(
        PublishingRevision $revision,
        ?Authenticatable $actor = null,
        ?string $reason = null,
    ): Version {
        $actor ??= Auth::user();

        if (! $actor instanceof Authenticatable
            || ! $actor instanceof Authorizable
            || ! $actor->can(PublishingStudioPermission::RollbackWorkspace->value)) {
            throw new AuthorizationException(__('capell-publishing-studio::workspace.revisions.rollback_release_forbidden'));
        }

        $target = $revision->publishedVersion;

        if (! $target instanceof Version) {
            throw new LogicException(__('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
        }

        if ($target->published_at === null || $target->is_live) {
            throw new LogicException(__('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
        }

        return (new Rollback)->rollbackTo($target, $actor, $reason);
    }
}
