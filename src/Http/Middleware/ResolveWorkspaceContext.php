<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Http\Middleware;

use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resolves a workspace to apply as the current context for the request.
 *
 * Precedence:
 *  1. Signed URL with `__workspace=<uuid>` query parameter — the primary
 *     mechanism for shareable previews. Drops a short-lived cookie so the
 *     preview survives navigation.
 *  2. Existing `cms_workspace` cookie (previously issued by the same signed
 *     flow).
 *  3. None → context remains live.
 *
 * Any permissions check is the responsibility of the gate / policy layer —
 * this middleware only resolves the identifier.
 */
final class ResolveWorkspaceContext
{
    public const string QUERY_PARAM = '__workspace';

    public const string TOKEN_PARAM = '__pl';

    public const string COOKIE_NAME = 'cms_workspace';

    public const int COOKIE_TTL_MINUTES = 240;

    public const string REQUEST_ATTRIBUTE = 'publishing_studio.preview_workspace';

    private const string COOKIE_VERSION = 'v2';

    private const string REQUEST_PREVIEW_LINK_ATTRIBUTE = 'publishing_studio.preview_link';

    private const string REQUEST_INVALID_COOKIE_ATTRIBUTE = 'publishing_studio.invalid_preview_cookie';

    private const string REQUEST_ENDED_PREVIEW_ATTRIBUTE = 'publishing_studio.ended_preview';

    private const string REQUEST_LAPSED_LINK_ATTRIBUTE = 'publishing_studio.lapsed_preview_link';

    /** A preview is never worth indexing: it shows work that has not been released. */
    private const string ROBOTS_TAG = 'noindex, nofollow, noarchive';

    public function handle(Request $request, Closure $next): Response
    {
        // Read before the page is drawn: a page that may be stored is drawn as for a guest, and the cookie would then not
        // belong to the person who opened the preview. Only a preview link sets the cookie, so no other visit asks who it is.
        $cookieHolder = $request->query(self::QUERY_PARAM) !== null ? $this->cookieSignatureContext($request) : null;
        $workspace = $this->resolve($request);

        if (! $workspace instanceof Workspace
            && ($request->attributes->get(self::REQUEST_ENDED_PREVIEW_ATTRIBUTE) === true || $request->attributes->get(self::REQUEST_LAPSED_LINK_ATTRIBUTE) === true)) {
            return $this->previewEnded($request);
        }

        $previousCacheDisabled = config('capell.disable_cache');
        $previousWorkspace = WorkspaceContext::current();

        WorkspaceContext::set($workspace);

        if ($workspace instanceof Workspace) {
            $request->attributes->set(self::REQUEST_ATTRIBUTE, $workspace);
        }

        if ($workspace instanceof Workspace) {
            config(['capell.disable_cache' => true]);
        }

        try {
            $response = $next($request);
        } finally {
            WorkspaceContext::set($previousWorkspace);
            config(['capell.disable_cache' => $previousCacheDisabled]);
        }

        if ($workspace instanceof Workspace) {
            $response = $this->appendPreviewIndicator($response, $workspace);
        }

        if ($workspace instanceof Workspace
            && $request->hasValidSignature()
            && $request->query(self::QUERY_PARAM) !== null) {
            $cookieValue = $this->signedCookieValue($request, $workspace, $cookieHolder);

            if ($cookieValue !== null) {
                $link = $request->attributes->get(self::REQUEST_PREVIEW_LINK_ATTRIBUTE);

                if ($link instanceof PreviewLink) {
                    $linkExpiresAt = $link->expires_at->timestamp;
                    $cookieExpiresAt = CarbonImmutable::now()->addMinutes(self::COOKIE_TTL_MINUTES)->timestamp;
                    $expiresAt = $linkExpiresAt < $cookieExpiresAt ? $linkExpiresAt : $cookieExpiresAt;

                    $response->headers->setCookie(
                        Cookie::create(self::COOKIE_NAME, $cookieValue)
                            ->withExpires(CarbonImmutable::createFromTimestamp($expiresAt))
                            ->withSecure($request->isSecure())
                            ->withHttpOnly(true)
                            ->withSameSite('lax'),
                    );
                }
            }
        }

        if ($request->attributes->get(self::REQUEST_INVALID_COOKIE_ATTRIBUTE) === true) {
            $response->headers->clearCookie(
                self::COOKIE_NAME,
                '/',
                null,
                $request->isSecure(),
                true,
                'lax',
            );
        }

        if ($workspace instanceof Workspace) {
            $response->headers->set('Cache-Control', 'private, no-store, no-cache, max-age=0, must-revalidate');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
            $response->headers->set('X-Robots-Tag', self::ROBOTS_TAG);
        }

        return $response;
    }

    /**
     * The workspace this person has open in preview, on a request that does not run in it, such as one from the admin.
     * The cookie is checked as on the site.
     */
    public function openIn(Request $request): ?Workspace
    {
        return $this->workspaceFromVerifiedCookie($request);
    }

    /**
     * A shared link to a workspace that was published or discarded says so instead of rendering stale draft context. One
     * that ran out or was revoked says that, because the live page in its place looks like a draft without the changes.
     */
    private function previewEnded(Request $request): Response
    {
        $hasLapsed = $request->attributes->get(self::REQUEST_LAPSED_LINK_ATTRIBUTE) === true;
        $title = $hasLapsed
            ? __('capell-publishing-studio::workspace.preview_link_lapsed.title')
            : __('capell-publishing-studio::workspace.preview_ended.title');
        $description = $hasLapsed
            ? __('capell-publishing-studio::workspace.preview_link_lapsed.description')
            : __('capell-publishing-studio::workspace.preview_ended.description');

        $response = response(
            '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex, nofollow"><title>'
            . e((string) $title) . '</title><p>'
            . e((string) $description) . '</p>',
            Response::HTTP_GONE,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'private, no-store, no-cache, max-age=0, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
                'X-Robots-Tag' => self::ROBOTS_TAG,
            ],
        );
        $response->headers->clearCookie(self::COOKIE_NAME, '/', null, $request->isSecure(), true, 'lax');

        return $response;
    }

    private function appendPreviewIndicator(Response $response, Workspace $workspace): Response
    {
        $content = $response->getContent();

        if (! is_string($content)
            || ! str_contains($content, '</body>')
            || str_contains($content, 'data-workspace-preview')) {
            return $response;
        }

        $indicator = view('capell-publishing-studio::components.workspace-preview-pill', [
            'workspace' => $workspace,
        ])->render();

        $response->setContent(str_replace('</body>', $indicator . '</body>', $content));

        return $response;
    }

    private function resolve(Request $request): ?Workspace
    {
        if ($request->hasValidSignature()) {
            $uuid = $request->query(self::QUERY_PARAM);
            if (is_string($uuid) && $uuid !== '') {
                $token = $request->query(self::TOKEN_PARAM);
                $previewLinksAvailable = $this->tableExists(TableName::resolve('preview_links'));

                if (is_string($token) && $token !== '' && $previewLinksAvailable) {
                    $link = PreviewLink::query()->where('token_hash', hash('sha256', $token))->first();
                    if (! $link instanceof PreviewLink || ! $link->isUsable()) {
                        $request->attributes->set(self::REQUEST_LAPSED_LINK_ATTRIBUTE, true);

                        return null;
                    }

                    $workspace = Workspace::query()->withTrashed()->whereKey($link->workspace_id)->first();
                    if (! $workspace instanceof Workspace || $workspace->uuid !== $uuid) {
                        return null;
                    }

                    if (! $workspace->isPreviewable()) {
                        $request->attributes->set(self::REQUEST_ENDED_PREVIEW_ATTRIBUTE, true);

                        return null;
                    }

                    $link->forceFill([
                        'last_accessed_at' => CarbonImmutable::now(),
                        'access_count' => $link->access_count + 1,
                    ])->save();

                    $request->attributes->set(self::REQUEST_PREVIEW_LINK_ATTRIBUTE, $link);

                    return $workspace;
                }

                if ($previewLinksAvailable) {
                    return null;
                }

                $workspace = Workspace::query()->withTrashed()->where('uuid', $uuid)->first();
                if ($workspace instanceof Workspace && ! $workspace->isPreviewable()) {
                    $request->attributes->set(self::REQUEST_ENDED_PREVIEW_ATTRIBUTE, true);

                    return null;
                }

                if ($workspace instanceof Workspace) {
                    return $workspace;
                }
            }
        }

        $workspace = $this->workspaceFromVerifiedCookie($request);

        if ($this->isPreviewUrlPastItsTime($request) && $workspace?->uuid !== $request->query(self::QUERY_PARAM)) {
            $request->attributes->set(self::REQUEST_LAPSED_LINK_ATTRIBUTE, true);

            return null;
        }

        return $workspace;
    }

    /** An address this site signed for a preview, whose time is over. A changed one is an ordinary visit. */
    private function isPreviewUrlPastItsTime(Request $request): bool
    {
        return is_string($request->query(self::QUERY_PARAM))
            && is_string($request->query(self::TOKEN_PARAM))
            && ! $request->hasValidSignature()
            && URL::hasCorrectSignature($request);
    }

    /**
     * Authenticated users must have permission to view the workspace
     * before a stored cookie is trusted — this prevents
     * a user whose workspace access was revoked from continuing to
     * operate under that context. Guests are allowed through so that
     * the server-issued signed-preview cookie flow continues to work.
     */
    private function userMayResolve(Request $request, Workspace $workspace): bool
    {
        $user = $request->user();

        if ($user === null) {
            return true;
        }

        try {
            return $user->can('view', $workspace);
        } catch (Throwable) {
            return false;
        }
    }

    private function signedCookieValue(Request $request, Workspace $workspace, ?string $context): ?string
    {
        if ($context === null) {
            return null;
        }

        $link = $request->attributes->get(self::REQUEST_PREVIEW_LINK_ATTRIBUTE);

        if (! $link instanceof PreviewLink) {
            return null;
        }

        $signature = $this->cookieSignature($workspace->uuid, $link->id, $context);

        return implode('|', [self::COOKIE_VERSION, $workspace->uuid, $link->id, $signature]);
    }

    private function workspaceFromVerifiedCookie(Request $request): ?Workspace
    {
        $cookieValue = $request->cookie(self::COOKIE_NAME);

        if (! is_string($cookieValue) || $cookieValue === '') {
            return null;
        }

        $parts = explode('|', $cookieValue);

        if (count($parts) !== 4 || $parts[0] !== self::COOKIE_VERSION) {
            $request->attributes->set(self::REQUEST_INVALID_COOKIE_ATTRIBUTE, true);

            return null;
        }

        [$version, $uuid, $linkId, $signature] = $parts;
        unset($version);

        if ($uuid === '' || ! ctype_digit($linkId) || $signature === '') {
            $request->attributes->set(self::REQUEST_INVALID_COOKIE_ATTRIBUTE, true);

            return null;
        }

        $context = $this->cookieSignatureContext($request);

        if ($context === null) {
            return null;
        }

        $expectedSignature = $this->cookieSignature($uuid, (int) $linkId, $context);

        if (! hash_equals($expectedSignature, $signature)) {
            $request->attributes->set(self::REQUEST_INVALID_COOKIE_ATTRIBUTE, true);

            return null;
        }

        $link = PreviewLink::query()->find((int) $linkId);
        $workspace = $link?->workspace;

        if (! $link instanceof PreviewLink
            || ! $link->isUsable()
            || ! $workspace instanceof Workspace
            || $workspace->uuid !== $uuid
            || ! $workspace->isPreviewable()
            || ! $this->userMayResolve($request, $workspace)) {
            $request->attributes->set(self::REQUEST_INVALID_COOKIE_ATTRIBUTE, true);

            return null;
        }

        $request->attributes->set(self::REQUEST_PREVIEW_LINK_ATTRIBUTE, $link);

        return $workspace;
    }

    private function cookieSignature(string $uuid, int $linkId, string $context): string
    {
        return hash_hmac('sha256', $uuid . '|' . $linkId . '|' . $context, $this->cookieSigningKey());
    }

    private function cookieSignatureContext(Request $request): ?string
    {
        $user = $request->user();

        if ($user !== null) {
            return 'user:' . $user->getAuthIdentifier();
        }

        if (! $request->hasSession()) {
            return null;
        }

        $sessionId = $request->session()->getId();

        return $sessionId !== '' ? 'session:' . $sessionId : null;
    }

    private function cookieSigningKey(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }

        return $key;
    }

    private function tableExists(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }
}
