<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\PreviewLink;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static string run(PreviewLink $link, string $path = '/') */
final class BuildPreviewLinkUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(PreviewLink $link, string $path = '/'): string
    {
        $link->loadMissing('workspace');

        $parameters = [
            ResolveWorkspaceContext::QUERY_PARAM => $link->workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ];
        $normalizedPath = ltrim($path, '/');

        if ($normalizedPath === '' || $normalizedPath === 'index.php') {
            return URL::temporarySignedRoute($this->rootRouteName(), $link->expires_at, $parameters);
        }

        return URL::temporarySignedRoute(
            'capell-frontend.page',
            $link->expires_at,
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
