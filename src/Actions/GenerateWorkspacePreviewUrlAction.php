<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Builds a temporary signed URL into the frontend that carries the workspace
 * UUID as the `__workspace` query parameter plus a short-lived preview-link
 * token. The `ResolveWorkspaceContext` middleware reads both on a valid
 * signature and drops a short lived cookie so subsequent navigation stays
 * inside the preview. The token is the authoritative validity key, allowing
 * admins to revoke a link or issue a newly signed URL when extending it.
 */
class GenerateWorkspacePreviewUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(
        Workspace $workspace,
        string $path = '/',
        ?int $ttlMinutes = null,
        ?Authenticatable $actor = null,
    ): string {
        $actor ??= Auth::user();

        if ($actor instanceof Authenticatable) {
            Gate::forUser($actor)->authorize('preview', $workspace);
        } else {
            Gate::authorize('preview', $workspace);
        }

        $ttl = $ttlMinutes ?? ResolveWorkspaceContext::COOKIE_TTL_MINUTES;
        $now = Date::now();
        $expiresAt = $now->copy()->addMinutes($ttl);

        $plainToken = PreviewLink::generateToken();
        $link = PreviewLink::query()->create([
            'workspace_id' => $workspace->id,
            'token' => $plainToken,
            'token_hash' => hash('sha256', $plainToken),
            'issued_by_type' => $actor instanceof Authenticatable ? $actor->getMorphClass() : null,
            'issued_by_id' => $actor instanceof Authenticatable ? $actor->getAuthIdentifier() : null,
            'issued_at' => $now,
            'expires_at' => $expiresAt,
        ]);

        $link->setRelation('workspace', $workspace);

        return BuildPreviewLinkUrlAction::run($link, $path);
    }
}
