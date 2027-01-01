<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Http\Controllers;

use Capell\Core\Support\Url\RedirectContext;
use Capell\Core\Support\Url\RedirectTargetPolicy;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class ExitWorkspacePreviewController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $redirect = $request->query('redirect');
        $target = is_string($redirect) && $redirect !== '' ? $this->safeRedirectTarget($redirect, $request) : '/';

        return redirect($target)->withCookie(Cookie::forget(ResolveWorkspaceContext::COOKIE_NAME));
    }

    private function safeRedirectTarget(string $redirect, Request $request): string
    {
        $target = resolve(RedirectTargetPolicy::class)
            ->validate(trim($redirect), RedirectContext::sameHost([$request->getHost()]))
            ->target;

        if ($target === null) {
            return '/';
        }

        // Keep only the path, so an accepted same-host URL cannot switch port or scheme.
        $path = parse_url($target, PHP_URL_PATH);
        $query = parse_url($target, PHP_URL_QUERY);
        $fragment = parse_url($target, PHP_URL_FRAGMENT);

        // Leaving a preview stays on the site: a browser reads a path that begins with two slashes as a host.
        if (is_string($path) && (str_starts_with($path, '//') || str_contains($path, '\\'))) {
            return '/';
        }

        return (is_string($path) && $path !== '' ? $path : '/')
            . (is_string($query) ? '?' . $query : '')
            . (is_string($fragment) ? '#' . $fragment : '');
    }
}
