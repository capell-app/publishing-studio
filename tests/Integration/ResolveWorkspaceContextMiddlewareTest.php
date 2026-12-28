<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    WorkspaceContext::clear();

    Route::get('/_workspace-preview-test', fn (): Response => new Response('ok'))
        ->name('workspace-preview-test');
});

afterEach(function (): void {
    WorkspaceContext::clear();
});

function invokeWorkspaceMiddleware(Request $request): Response
{
    $middleware = new ResolveWorkspaceContext;

    return $middleware->handle($request, function (Request $request): Response {
        $response = new Response('ok');
        $response->headers->set('X-Workspace-Context-Id', (string) (WorkspaceContext::current()->id ?? ''));

        $workspace = $request->attributes->get(ResolveWorkspaceContext::REQUEST_ATTRIBUTE);
        $response->headers->set('X-Workspace-Preview-Id', $workspace instanceof Workspace ? (string) $workspace->id : '');

        return $response;
    });
}

it('resolves a workspace from a valid signed URL with preview token without dropping a persistent cookie', function (): void {
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    $response = invokeWorkspaceMiddleware(Request::create($signedUrl));

    $responseCookies = array_filter(
        $response->headers->getCookies(),
        fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME,
    );

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe((string) $workspace->id)
        ->and($response->headers->get('X-Workspace-Preview-Id'))->toBe((string) $workspace->id)
        ->and(WorkspaceContext::current())->toBeNull()
        ->and($responseCookies)->toBeEmpty();
});

it('adds a visible preview indicator to signed workspace html', function (): void {
    $workspace = Workspace::factory()->create(['name' => 'Launch draft']);
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);
    $signedUrl = URL::temporarySignedRoute('workspace-preview-test', now()->addHour(), [
        ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
        ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
    ]);

    $response = (new ResolveWorkspaceContext)->handle(
        Request::create($signedUrl),
        fn (): Response => new Response('<html><body>Draft content</body></html>'),
    );

    expect($response->getContent())
        ->toContain('data-workspace-preview', 'Launch draft', 'Exit preview')
        ->not->toContain($workspace->uuid);
});

it('rejects a signed URL that carries a workspace uuid without a preview token', function (): void {
    $workspace = Workspace::factory()->create();

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid],
    );

    $response = invokeWorkspaceMiddleware(Request::create($signedUrl));

    $responseCookies = array_filter(
        $response->headers->getCookies(),
        fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME,
    );

    expect(WorkspaceContext::current())->toBeNull()
        ->and($responseCookies)->toBeEmpty();
});

it('rejects a preview token whose workspace uuid does not match the signed URL', function (): void {
    $workspaceA = Workspace::factory()->create();
    $workspaceB = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspaceA->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspaceB->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    invokeWorkspaceMiddleware(Request::create($signedUrl));

    expect(WorkspaceContext::current())->toBeNull();
});

it('ignores a raw workspace cookie when no signed URL is present', function (): void {
    $workspace = Workspace::factory()->create();

    $request = Request::create('/_workspace-preview-test');
    $request->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $workspace->uuid);

    $response = invokeWorkspaceMiddleware($request);

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe('')
        ->and(WorkspaceContext::current())->toBeNull();
});

it('clears an unsigned workspace cookie', function (): void {
    $workspace = Workspace::factory()->create();

    $request = Request::create('/_workspace-preview-test');
    $request->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $workspace->uuid);

    $response = invokeWorkspaceMiddleware($request);

    $responseCookies = array_filter(
        $response->headers->getCookies(),
        fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME,
    );

    expect($responseCookies)->toHaveCount(1)
        ->and(array_values($responseCookies)[0]->getValue())->toBeNull()
        ->and(array_values($responseCookies)[0]->getExpiresTime())->toBeLessThan(Date::now()->getTimestamp());
});

it('shows visitors the live site whatever workspace a session names', function (): void {
    $workspace = Workspace::factory()->create();
    $session = new Store('test', new ArraySessionHandler(30));
    // What the workspace switcher stored in sessions that are still open after an update.
    $session->put('cms_workspace_id', $workspace->id);
    $request = Request::create('/_workspace-preview-test');
    $request->setLaravelSession($session);

    expect(invokeWorkspaceMiddleware($request)->headers->get('X-Workspace-Context-Id'))->toBe('')
        ->and(WorkspaceContext::current())->toBeNull();
});

it('falls back to null context when no hint is supplied', function (): void {
    $response = invokeWorkspaceMiddleware(Request::create('/_workspace-preview-test'));

    $responseCookies = array_filter(
        $response->headers->getCookies(),
        fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME,
    );

    expect(WorkspaceContext::current())->toBeNull()
        ->and($responseCookies)->toBeEmpty();
});

it('ignores a signed URL with a bogus signature', function (): void {
    $workspace = Workspace::factory()->create();

    $request = Request::create(
        '/_workspace-preview-test?' . http_build_query([
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            'signature' => 'bogus',
            'expires' => now()->addHour()->timestamp,
        ]),
    );

    invokeWorkspaceMiddleware($request);

    expect(WorkspaceContext::current())->toBeNull();
});

it('resolves workspace via valid preview link token and increments access metadata', function (): void {
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    $response = invokeWorkspaceMiddleware(Request::create($signedUrl));

    $link->refresh();

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe((string) $workspace->id)
        ->and(WorkspaceContext::current())->toBeNull()
        ->and($link->access_count)->toBe(1)
        ->and($link->last_accessed_at)->not->toBeNull();
});

it('marks preview workspace responses private and bypasses frontend cache only during the request', function (): void {
    config(['capell.disable_cache' => false]);

    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    $middleware = new ResolveWorkspaceContext;
    $response = $middleware->handle(
        Request::create($signedUrl),
        function (): Response {
            expect(config('capell.disable_cache'))->toBeTrue();
            expect(WorkspaceContext::current())->not->toBeNull();

            return new Response('ok');
        },
    );

    expect($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->headers->get('Expires'))->toBe('0')
        ->and(WorkspaceContext::current())->toBeNull()
        ->and(config('capell.disable_cache'))->toBeFalse();
});

it('restores an existing workspace context after handling a preview request', function (): void {
    $previousWorkspace = Workspace::factory()->create();
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    WorkspaceContext::set($previousWorkspace);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    $response = invokeWorkspaceMiddleware(Request::create($signedUrl));

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe((string) $workspace->id)
        ->and(WorkspaceContext::current()?->id)->toBe($previousWorkspace->id);
});

it('rejects a revoked preview link token', function (): void {
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subHour(),
        'expires_at' => CarbonImmutable::now()->addHour(),
        'revoked_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    invokeWorkspaceMiddleware(Request::create($signedUrl));

    expect(WorkspaceContext::current())->toBeNull();
});

it('rejects an expired preview link token even if the URL signature is still valid', function (): void {
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subHours(2),
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'workspace-preview-test',
        now()->addHour(),
        [
            ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
            ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
        ],
    );

    invokeWorkspaceMiddleware(Request::create($signedUrl));

    expect(WorkspaceContext::current())->toBeNull();
});

it('invalidates a signed preview cookie when its preview link is revoked', function (): void {
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);
    $sessionStore = new Store('test', new ArraySessionHandler(30));
    $signedUrl = URL::temporarySignedRoute('workspace-preview-test', now()->addHour(), [
        ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
        ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
    ]);
    $signedRequest = Request::create($signedUrl);
    $signedRequest->setLaravelSession($sessionStore);

    $signedResponse = invokeWorkspaceMiddleware($signedRequest);
    $previewCookie = collect($signedResponse->headers->getCookies())
        ->first(fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME);

    expect($previewCookie)->toBeInstanceOf(Cookie::class);
    throw_unless($previewCookie instanceof Cookie, RuntimeException::class, 'Expected a preview cookie.');

    $link->forceFill(['revoked_at' => CarbonImmutable::now()])->save();

    $cookieRequest = Request::create('/_workspace-preview-test');
    $cookieRequest->setLaravelSession($sessionStore);
    $cookieRequest->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $previewCookie->getValue());

    $response = invokeWorkspaceMiddleware($cookieRequest);
    $clearedCookie = collect($response->headers->getCookies())
        ->first(fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME);

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe('')
        ->and($clearedCookie)->toBeInstanceOf(Cookie::class)
        ->and($clearedCookie?->getExpiresTime())->toBeLessThanOrEqual(Date::now()->getTimestamp());
});

it('invalidates a signed preview cookie when its preview link expires', function (): void {
    CarbonImmutable::setTestNow('2026-07-12 12:00:00');

    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addMinutes(10),
    ]);
    $sessionStore = new Store('test', new ArraySessionHandler(30));
    $signedUrl = URL::temporarySignedRoute('workspace-preview-test', now()->addHour(), [
        ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
        ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
    ]);
    $signedRequest = Request::create($signedUrl);
    $signedRequest->setLaravelSession($sessionStore);

    $signedResponse = invokeWorkspaceMiddleware($signedRequest);
    $previewCookie = collect($signedResponse->headers->getCookies())
        ->first(fn (Cookie $cookie): bool => $cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME);

    expect($previewCookie)->toBeInstanceOf(Cookie::class)
        ->and($previewCookie?->getExpiresTime())->toBeLessThanOrEqual($link->expires_at->timestamp);
    throw_unless($previewCookie instanceof Cookie, RuntimeException::class, 'Expected a preview cookie.');

    CarbonImmutable::setTestNow('2026-07-12 12:11:00');

    $cookieRequest = Request::create('/_workspace-preview-test');
    $cookieRequest->setLaravelSession($sessionStore);
    $cookieRequest->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $previewCookie->getValue());

    $response = invokeWorkspaceMiddleware($cookieRequest);

    expect($response->headers->get('X-Workspace-Context-Id'))->toBe('');

    CarbonImmutable::setTestNow();
});

it('ignores a cookie-supplied workspace for an authenticated user who lacks view permission', function (): void {
    $workspace = Workspace::factory()->create();

    $user = User::factory()->create();

    $request = Request::create('/_workspace-preview-test');
    $request->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $workspace->uuid);
    $request->setUserResolver(fn () => $user);

    invokeWorkspaceMiddleware($request);

    expect(WorkspaceContext::current())->toBeNull();
});

function signedPreviewUrlFor(Workspace $workspace): string
{
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    return URL::temporarySignedRoute('workspace-preview-test', now()->addHour(), [
        ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
        ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
    ]);
}

it('tells crawlers not to index a workspace preview', function (): void {
    $workspace = Workspace::factory()->create();

    $response = invokeWorkspaceMiddleware(Request::create(signedPreviewUrlFor($workspace)));

    expect($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow, noarchive')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('sends no robots header on an ordinary live request', function (): void {
    $response = invokeWorkspaceMiddleware(Request::create('/_workspace-preview-test'));

    expect($response->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('answers a preview link to a published or discarded workspace with an ended notice, not stale draft context', function (WorkspaceStatusEnum $status): void {
    $workspace = Workspace::factory()->create(['status' => $status->value]);
    $reached = false;

    $response = (new ResolveWorkspaceContext)->handle(
        Request::create(signedPreviewUrlFor($workspace)),
        function () use (&$reached): Response {
            $reached = true;

            return new Response('draft content');
        },
    );

    expect($response->getStatusCode())->toBe(Response::HTTP_GONE)
        ->and($reached)->toBeFalse()
        ->and((string) $response->getContent())->not->toContain('draft content')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow, noarchive')
        ->and(WorkspaceContext::current())->toBeNull();
})->with([
    'published' => [WorkspaceStatusEnum::Published],
    'abandoned' => [WorkspaceStatusEnum::Abandoned],
]);

it('answers a preview link to a soft-deleted workspace with the ended notice', function (): void {
    $workspace = Workspace::factory()->create();
    $url = signedPreviewUrlFor($workspace);
    $workspace->delete();

    $response = invokeWorkspaceMiddleware(Request::create($url));

    expect($response->getStatusCode())->toBe(Response::HTTP_GONE);
});

it('keeps a visitor holding a preview cookie off pages shared with other sessions', function (): void {
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $page = Page::factory()->create(['site_id' => $domain->site_id]);
    PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->forceDelete();
    PageUrl::factory()->create([
        'site_id' => $domain->site_id,
        'language_id' => $domain->language_id,
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'url' => '/listing',
        'type' => null,
        'status' => true,
    ]);
    $pages = resolve(AnonymousSessionPages::class);
    $pages->declarePageType((string) $page->blueprint?->key);

    $visitor = Request::create('https://example.test/listing');
    $previewer = Request::create('https://example.test/listing');
    $previewer->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, 'preview');

    expect($pages->matches($visitor))->toBeTrue()
        ->and($pages->matches($previewer))->toBeFalse();
});
