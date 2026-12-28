<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Url\UrlPathNormalizer;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Override;

/**
 * Finds links in the text of a workspace's pages that lead nowhere on the site.
 *
 * An address counts as broken only when no page, redirect or route of the application
 * answers it. What it finds is a warning and never stops a publish or a schedule: an
 * approved workspace can no longer be changed, and Capell cannot see an address that
 * another program serves on the same domain. Files are left out for the same reason.
 */
class BrokenLinkCheck implements PublishCheck
{
    use ReadsPageText;

    #[Override]
    public function identifier(): string
    {
        return 'broken-links';
    }

    #[Override]
    public function label(): string
    {
        return (string) __('capell-publishing-studio::workspace.checks.internal_link_integrity');
    }

    #[Override]
    public function run(Workspace $workspace): PublishCheckResult
    {
        $messages = [];
        $entityRefs = [];
        $addresses = [];
        // Asked for once: with cached routes, Laravel builds every route again each time.
        $routes = array_filter(Route::getRoutes()->get('GET'), static fn (RegisteredRoute $route): bool => ! $route->isFallback);

        foreach ($this->pageTexts($workspace) as $text) {
            $links = $this->internalLinks($text->html);

            if ($links === []) {
                continue;
            }

            $known = $addresses[$text->site->id] ??= $this->addresses($text->site);
            // Redirects of the same workspace count, so they are looked up inside it.
            $broken = WorkspaceContext::runWith($workspace, fn (): array => $this->broken($links, $known, $routes, $text->site, $text->language));

            foreach ($broken as $link) {
                $messages[] = (string) __('capell-publishing-studio::workspace.checks.internal_link_missing', [
                    'page' => $text->name,
                    'url' => $link,
                ]);
                $entityRefs[] = $text->reference;
            }
        }

        return new PublishCheckResult(
            identifier: $this->identifier(),
            label: $this->label(),
            severity: $messages === [] ? PublishCheckSeverity::Info : PublishCheckSeverity::Warn,
            messages: $messages,
            entityRefs: $entityRefs,
        );
    }

    /**
     * Every address of the site, live or planned in any workspace, and those of
     * other sites that live below a path of the same domain.
     *
     * @return array<string, true>
     */
    private function addresses(Site $site): array
    {
        $addresses = [];

        foreach ($this->storedAddresses($site->id) as $url) {
            $addresses[$this->spelling($url)] = true;
        }

        $hosts = $site->siteDomains->toBase()->map(static fn (SiteDomain $domain): string => mb_strtolower((string) $domain->domain))->unique();

        foreach (SiteDomain::query()->enabled()->where('site_id', '!=', $site->id)->get() as $domain) {
            $host = mb_strtolower((string) $domain->domain);

            // A domain without a name answers on every one.
            if ($host !== '' && $hosts->doesntContain('') && $hosts->doesntContain($host)) {
                continue;
            }

            foreach ($this->storedAddresses($domain->site_id, $domain->language_id) as $url) {
                $addresses[$this->spelling(UrlPathNormalizer::joinPrefix('/' . trim((string) $domain->path, '/'), $url))] = true;
            }
        }

        return $addresses;
    }

    /** @return array<int, string> */
    private function storedAddresses(int $siteId, ?int $languageId = null): array
    {
        $query = PageUrl::query()->withoutGlobalScope(WorkspaceContextScope::class)->where('site_id', $siteId)->enabled();

        if ($languageId !== null) {
            $query->where('language_id', $languageId);
        }

        return array_filter($query->pluck('url')->all(), is_string(...));
    }

    /** Core leads a visitor from another spelling, such as /About-Us, to the page, so all count as one. */
    private function spelling(string $address): string
    {
        return '/' . trim(mb_strtolower(rawurldecode($address)), '/');
    }

    /**
     * @param  list<string>  $links
     * @param  array<string, true>  $addresses
     * @param  array<array-key, RegisteredRoute>  $routes
     * @return list<string>
     */
    private function broken(array $links, array $addresses, array $routes, Site $site, ?Language $language): array
    {
        $domains = $site->siteDomains->toBase();
        $prefixes = $domains->map(static fn (SiteDomain $domain): string => '/' . trim((string) $domain->path, '/'))->unique();
        $origins = $domains->map(static fn (SiteDomain $domain): string => rtrim($domain->root_url, '/'))->unique()->values()->all();

        return array_values(array_filter($links, function (string $link) use ($addresses, $routes, $prefixes, $origins, $site, $language): bool {
            $path = UrlPathNormalizer::canonicalEncoding('/' . trim((string) preg_replace('/[?#].*$/s', '', $link), '/'));
            $spelling = $this->spelling($path);

            // An address is stored without the path of its domain, such as /de.
            if ($prefixes->map(static fn (string $prefix): string => UrlPathNormalizer::stripPrefix($spelling, mb_strtolower($prefix)))
                ->push($spelling)
                ->unique()
                ->contains(fn (string $address): bool => $this->isKnown($address, $addresses))) {
                return false;
            }

            if (pathinfo($path, PATHINFO_EXTENSION) !== ''
                || file_exists(public_path(rawurldecode($path)))
                || $this->applicationAnswers($path, $origins, $routes)) {
                return false;
            }

            return ! $language instanceof Language || $prefixes->map(static fn (string $prefix): string => UrlPathNormalizer::stripPrefix($path, $prefix))
                ->push($path)
                ->unique()
                ->doesntContain(static fn (string $address): bool => resolve(RedirectResolver::class)->resolve($site, $language, $address) instanceof RedirectDecisionData);
        }));
    }

    /** @param  array<string, true>  $addresses */
    private function isKnown(string $address, array $addresses): bool
    {
        if (isset($addresses[$address])) {
            return true;
        }

        // A list or an event answers page numbers and dates below its own address: /blog/page/2, /fair/2026-05-01.
        if (preg_match('~/\d[\d-]*$~', $address) === 1
            && array_any([dirname($address), dirname($address, 2)], static fn (string $parent): bool => $parent !== '/' && isset($addresses[$parent]))) {
            return true;
        }

        return array_any(array_keys($addresses), static fn (string $known): bool => str_contains($known, '*') && Str::is($known, $address));
    }

    /**
     * A route other than the one that looks for a page, on any domain of the site.
     *
     * @param  array<int, string>  $origins
     * @param  array<array-key, RegisteredRoute>  $routes
     */
    private function applicationAnswers(string $path, array $origins, array $routes): bool
    {
        $requests = array_map(static fn (string $origin): Request => Request::create($origin . $path), $origins === [] ? [''] : $origins);

        return array_any(
            $routes,
            static fn (RegisteredRoute $route): bool => array_any($requests, static fn (Request $request): bool => $route->matches($request)),
        );
    }

    /**
     * Links that begin with one slash. Two begin the address of another site.
     * Only those of a real tag: a page may show HTML as an example.
     *
     * @return list<string>
     */
    private function internalLinks(string $html): array
    {
        preg_match_all('/<(?:a|area)\b[^>]*?\shref\s*=\s*(["\'])(\/(?!\/).*?)\1/is', $html, $matches);

        return array_values(array_unique(array_map(html_entity_decode(...), $matches[2])));
    }
}
