<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keep the revocation token while renewing the stored access window.
 * Call BuildPreviewLinkUrlAction to hand off a URL signed for the new expiry;
 * previously issued URLs retain their original signature expiry.
 */
class ExtendPreviewLinkAction
{
    use AsFake;
    use AsObject;

    public function handle(PreviewLink $link, int $extraMinutes, Authenticatable $actor): PreviewLink
    {
        throw_if($extraMinutes <= 0, InvalidArgumentException::class, 'Extension must be positive.');

        return DB::transaction(function () use ($link, $extraMinutes, $actor): PreviewLink {
            /** @var PreviewLink $current */
            $current = PreviewLink::query()->lockForUpdate()->findOrFail($link->getKey());
            $workspace = $current->workspace()->first();

            throw_unless($workspace instanceof Workspace, AuthorizationException::class);
            Gate::forUser($actor)->authorize('preview', $workspace);
            throw_if($current->isRevoked(), AuthorizationException::class);

            $now = CarbonImmutable::now();
            $base = $current->expires_at->greaterThan($now) ? $current->expires_at : $now;
            $current->setRelation('workspace', $workspace);
            $current->expires_at = $base->addMinutes($extraMinutes);
            $current->save();

            return $current;
        });
    }
}
