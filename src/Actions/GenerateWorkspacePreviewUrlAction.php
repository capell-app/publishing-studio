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
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Builds a temporary signed URL into the frontend that carries the workspace
 * UUID as the `__workspace` query parameter plus a short-lived preview-link
 * token. The `ResolveWorkspaceContext` middleware reads both on a valid
 * signature and drops a short lived cookie so subsequent navigation stays
 * inside the preview. The token is the authoritative validity key, allowing
 * admins to revoke or extend a link after issue.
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
        $expiresAt = $now->addMinutes($ttl);

        $plainToken = PreviewLink::generateToken();
        PreviewLink::query()->create([
            'workspace_id' => $workspace->id,
            'token' => $plainToken,
            'token_hash' => hash('sha256', $plainToken),
            'issued_by_type' => $actor instanceof Authenticatable ? $actor->getMorphClass() : null,
            'issued_by_id' => $actor instanceof Authenticatable ? $actor->getAuthIdentifier() : null,
            'issued_at' => $now,
            'expires_at' => $expiresAt,
        ]);

        $parameters = [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $plainToken,
        ];

        $normalizedPath = ltrim($path, '/');

        if ($normalizedPath === '' || $normalizedPath === 'index.php') {
            return URL::temporarySignedRoute($this->rootRouteName(), $expiresAt, $parameters);
        }

        return URL::temporarySignedRoute(
            'capell-frontend.page',
            $expiresAt,
            array_merge(['url' => $normalizedPath], $parameters),
        );
    }

    private function rootRouteName(): string
    {
        Route::getRoutes()->refreshNameLookups();

        $configuredRouteName = config('capell.publishing-studio.preview.home_route', 'capell-frontend.home');
        $routeNames = array_filter([
            is_string($configuredRouteName) && $configuredRouteName !== '' ? $configuredRouteName : null,
            'capell-frontend.home',
            'capell-frontend.index',
            'capell-frontend.index.php',
        ], static fn (?string $routeName): bool => $routeName !== null);

        foreach (array_unique($routeNames) as $routeName) {
            if (Route::has($routeName)) {
                return $routeName;
            }
        }

        return 'capell-frontend.index';
    }
}
