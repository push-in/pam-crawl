<?php

declare(strict_types=1);

namespace Pam\Crawl\Discover;

use Pam\Crawl\Fetch\Fetcher;
use Pam\Crawl\Fetch\IterableSource;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;
use Pam\Crawl\Page;

/**
 * Tier 2 (no browser): find the JSON APIs a page's JavaScript would call, then
 * call them directly. Framework data routes are derived exactly (Next.js
 * /_next/data, Nuxt _payload.json, Gatsby page-data, WordPress REST, Shopify
 * .json); other endpoints are mined from inline scripts and same-site bundles
 * (fetch/axios/XHR/GraphQL string literals) and verified with safe GET requests.
 *
 *   foreach ($page->api() as $endpoint) { $endpoint->data ... }
 */
final class ApiDiscovery
{
    private const string LITERAL = '#(?<q>["\'`])(?<u>(?:https?://[^"\'`\s<>]{4,300}|/[A-Za-z0-9_\-./]{1,200})(?:\?[^"\'`\s<>]{0,200})?)\k<q>#';
    private const string API_HINT = '#(^|/)(api|graphql|gql|rest|v[1-9]|wp-json|_next/data|ajax|json|rpc|query|search|feed)(/|\.|$|\?)#i';
    private const string STATIC = '#\.(js|mjs|css|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|otf|eot|mp4|webm|mp3|pdf|zip|html?)(\?|$)#i';

    public function __construct(
        private readonly Options $options = new Options(),
        private readonly int $maxBundles = 8,
        private readonly int $maxProbes = 12,
        private readonly int $maxBundleBytes = 3_000_000,
    ) {
    }

    /** @return list<ApiEndpoint> verified endpoints first, then unverified candidates */
    public function discover(Page $page, bool $verify = true): array
    {
        $candidates = [];
        foreach ($this->framework($page) as $endpoint) {
            $candidates[$endpoint->url] = $endpoint;
        }
        $inline = '';
        foreach ($page->select('script:not([src])') as $script) {
            $code = $script->textContent ?? '';
            if (strlen($code) < 500_000 && !str_contains(strtolower((string) $script->getAttribute('type')), 'json')) {
                $inline .= $code . "\n";
            }
        }
        foreach ($this->mine($inline, $page->baseUrl, 'inline') as $endpoint) {
            $candidates[$endpoint->url] ??= $endpoint;
        }
        foreach ($this->bundles($page) as $code) {
            foreach ($this->mine($code, $page->baseUrl, 'bundle') as $endpoint) {
                $candidates[$endpoint->url] ??= $endpoint;
            }
        }
        $list = array_values($candidates);
        return $verify ? $this->verify($list) : $list;
    }

    /** @return list<ApiEndpoint> exact data routes of known frameworks */
    public function framework(Page $page): array
    {
        $out = [];
        $base = $page->finalUrl;
        $path = (string) (parse_url($base, PHP_URL_PATH) ?: '/');
        $origin = self::origin($base);
        $query = parse_url($base, PHP_URL_QUERY);
        $suffix = is_string($query) && $query !== '' ? '?' . $query : '';

        $next = $page->embedded['next'] ?? null;
        if (is_array($next) && is_string($next['buildId'] ?? null) && ($next['isFallback'] ?? false) !== true && ($next['gssp'] ?? $next['gsp'] ?? true)) {
            $route = rtrim($path, '/');
            $locale = is_string($next['locale'] ?? null) && $next['locale'] !== ($next['defaultLocale'] ?? null) ? '/' . $next['locale'] : '';
            $out[] = new ApiEndpoint($origin . '/_next/data/' . rawurlencode($next['buildId']) . $locale . ($route === '' ? '/index' : $route) . '.json' . $suffix, 'next-data');
        }
        if (isset($page->embedded['nuxt']) || $page->first('#__nuxt, #__NUXT_DATA__') !== null) {
            $out[] = new ApiEndpoint($origin . rtrim($path, '/') . '/_payload.json', 'nuxt-payload');
        }
        if ($page->first('#___gatsby') !== null) {
            $route = trim($path, '/');
            $out[] = new ApiEndpoint($origin . '/page-data/' . ($route === '' ? 'index' : $route) . '/page-data.json', 'gatsby-page-data');
        }
        $wp = $page->first('link[rel="https://api.w.org/"]');
        if ($wp !== null) {
            $api = Url::resolve($base, (string) $wp->getAttribute('href'));
            $slug = basename(rtrim($path, '/'));
            if ($slug !== '' && $slug !== '/') {
                $out[] = new ApiEndpoint(rtrim($api, '/') . '/wp/v2/posts?slug=' . rawurlencode($slug), 'wp-json');
                $out[] = new ApiEndpoint(rtrim($api, '/') . '/wp/v2/pages?slug=' . rawurlencode($slug), 'wp-json');
            }
            foreach ($page->select('link[rel="alternate"][type="application/json"]') as $alt) {
                $out[] = new ApiEndpoint(Url::resolve($base, (string) $alt->getAttribute('href')), 'wp-json');
            }
        }
        if (preg_match('#cdn\.shopify\.com|Shopify\.theme#', substr($page->html, 0, 200_000)) && preg_match('#/products/[^/]+/?$#', $path)) {
            $out[] = new ApiEndpoint($origin . rtrim($path, '/') . '.json', 'shopify');
        }
        return $out;
    }

    /** @return list<ApiEndpoint> */
    public function mine(string $code, string $baseUrl, string $source): array
    {
        if ($code === '') {
            return [];
        }
        $origin = self::origin($baseUrl);
        $domain = Url::domain($baseUrl);
        $out = [];
        $code = str_replace('\\/', '/', $code); // JSON-escaped URLs inside serialized state
        if (!preg_match_all(self::LITERAL, $code, $matches, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($matches as $m) {
            $raw = rtrim($m['u'], '\\');
            if (str_contains($raw, '\\')) {
                $decoded = json_decode('"' . str_replace('"', '\\"', $raw) . '"');
                $raw = is_string($decoded) ? $decoded : $raw;
            }
            $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5);
            if (str_contains($raw, '${') || str_contains($raw, '{{') || preg_match(self::STATIC, $raw) || !preg_match(self::API_HINT, $raw)) {
                continue;
            }
            $url = str_starts_with($raw, "//") ? "https:" . $raw : (str_starts_with($raw, "/") ? $origin . $raw : $raw);
            $host = Url::domain($url);
            if ($host !== $domain && !preg_match('#(^|\.)(api|graphql|gql)\.#', Url::host($url))) {
                continue; // third-party analytics/CDNs: not this site's data
            }
            $kind = preg_match('#graphql|/gql\b#i', $url) ? 'graphql' : $source;
            $out[$url] = new ApiEndpoint($url, $kind, $kind === 'graphql' ? 'POST' : 'GET');
            if (count($out) >= 200) {
                break;
            }
        }
        return array_values($out);
    }

    /**
     * Fetch same-site endpoints with GET (never POST, never with a path placeholder) and keep JSON answers.
     * @param list<ApiEndpoint> $candidates
     * @return list<ApiEndpoint>
     */
    public function verify(array $candidates): array
    {
        $probe = [];
        foreach ($candidates as $c) {
            // never touch endpoints whose name implies a side effect, even with GET
            if ($c->method === 'GET' && count($probe) < $this->maxProbes && !preg_match('#/:\w+|\[\w+\]|%7B#', $c->url)
                && !preg_match('#(submit|contact|report|login|logout|signin|signup|register|delete|remove|subscribe|unsubscribe|checkout|cart|order|pay|track|event|collect|beacon|log)(\b|[/_-]|$)#i', (string) parse_url($c->url, PHP_URL_PATH))) {
                $probe[$c->url] = $c;
            }
        }
        if ($probe === []) {
            return $candidates;
        }
        $options = $this->options->with(['retries' => 0, 'timeout' => min(10.0, $this->options->timeout), 'acceptTypes' => ['json', 'javascript', 'text/plain'], 'headers' => ['accept' => 'application/json, */*;q=0.5', 'x-requested-with' => 'XMLHttpRequest'] + $this->options->headers, 'cachePath' => null]);
        $verified = [];
        foreach ((new Fetcher($options))->run(new IterableSource(array_map(static fn (string $u): Request => new Request($u), array_keys($probe)))) as $response) {
            $c = $probe[$response->request->url];
            $data = $response->ok() ? json_decode($response->body, true) : null;
            if (is_array($data) && $data !== []) {
                $verified[$c->url] = new ApiEndpoint($response->url, $c->source, 'GET', $response->status, $data, strlen($response->body), true);
            }
        }
        $rest = array_values(array_filter($candidates, static fn (ApiEndpoint $c): bool => !isset($verified[$c->url])));
        return [...array_values($verified), ...$rest];
    }

    /** @return \Generator<int, string> */
    private function bundles(Page $page): \Generator
    {
        $domain = Url::domain($page->baseUrl);
        $urls = [];
        foreach ($page->select('script[src]') as $script) {
            $src = Url::resolve($page->baseUrl, (string) $script->getAttribute('src'));
            $host = Url::host($src);
            // the site's own bundles (or its asset CDN subdomain); skip third-party tags
            if (Url::domain($src) === $domain || preg_match('#(^|\.)(static|assets|cdn|js)\.#', $host) && str_contains($host, explode('.', $domain)[0])) {
                if (!preg_match('#(gtag|analytics|gtm|segment|hotjar|sentry|recaptcha|polyfill)#i', $src)) {
                    $urls[] = $src;
                }
            }
            if (count($urls) >= $this->maxBundles) {
                break;
            }
        }
        if ($urls === []) {
            return;
        }
        $options = $this->options->with(['retries' => 0, 'timeout' => min(15.0, $this->options->timeout), 'acceptTypes' => ['javascript', 'ecmascript', 'text/plain', 'json'], 'maxBytes' => $this->maxBundleBytes, 'cachePath' => null]);
        foreach ((new Fetcher($options))->run(new IterableSource($urls)) as $response) {
            if ($response->ok()) {
                yield $response->body;
            }
        }
    }

    private static function origin(string $url): string
    {
        $p = parse_url($url);
        return (is_array($p) ? ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') : '');
    }
}
