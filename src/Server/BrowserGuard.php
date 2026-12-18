<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/**
 * Keeps web pages in the user's browser from driving the server: a page on
 * another site can send simple requests to 127.0.0.1 (CSRF) and, after DNS
 * rebinding, read the answers under its own name. The MCP Streamable HTTP
 * transport asks servers to validate Origin for the same reason.
 *
 *  - Host: loopback names (`localhost`, `127.0.0.1`, `[::1]`, any port) and
 *    the names in CRAWL_ALLOWED_HOSTS (`*` = any). A request without Host
 *    passes: browsers always send one.
 *  - Origin: the server's own origin (the page served by /playground or
 *    /dashboard) and the origins in CRAWL_ALLOWED_ORIGINS. A request without
 *    Origin (curl, SDKs, MCP clients) passes.
 *  - Sec-Fetch-Site `cross-site` / `same-site` without an allowed Origin is
 *    refused on every route that carries data: it catches requests a page
 *    triggers without sending Origin (`<img src=…/llm/…>`, links).
 *  - A request body must be JSON (`application/json` or `+json`), so a
 *    cross-origin fetch() needs a CORS preflight, which the server never
 *    grants.
 */
final readonly class BrowserGuard
{
    private const array LOOPBACK = ['localhost', '127.0.0.1', '::1'];

    /** @var list<string> lower-case host names, no port, no trailing dot */
    private array $hosts;

    /** @var list<string> lower-case `scheme://host[:port]` */
    private array $origins;

    /**
     * @param list<string> $hosts extra Host names (`crawl.example.com`; `*` allows any)
     * @param list<string> $origins browser origins allowed to call the API (`https://app.example.com`)
     */
    public function __construct(array $hosts = [], array $origins = [])
    {
        $this->hosts = array_values(array_filter(array_map(self::hostName(...), $hosts), static fn (string $h): bool => $h !== ''));
        $this->origins = array_values(array_filter(array_map(self::origin(...), $origins), static fn (string $o): bool => $o !== ''));
    }

    /** CRAWL_ALLOWED_HOSTS and CRAWL_ALLOWED_ORIGINS, comma-separated. */
    public static function fromEnv(): self
    {
        return new self(self::list(getenv('CRAWL_ALLOWED_HOSTS')), self::list(getenv('CRAWL_ALLOWED_ORIGINS')));
    }

    /** Host and Origin checks, before routing; null when the request may go on. */
    public function checkSource(HttpRequest $r): ?HttpReply
    {
        $host = $r->header('host');
        if ($host !== null && !$this->hostAllowed($host)) {
            return HttpReply::error(403, 'Host not allowed. Add it to CRAWL_ALLOWED_HOSTS to serve under this name.');
        }
        $origin = $r->header('origin');
        if ($origin !== null && !$this->originAllowed($origin, $host)) {
            return HttpReply::error(403, 'Origin not allowed. Add it to CRAWL_ALLOWED_ORIGINS to call the API from that page.');
        }
        return null;
    }

    /** Fetch metadata check for a route that carries data or starts work. */
    public function checkSite(HttpRequest $r): ?HttpReply
    {
        $site = strtolower(trim((string) $r->header('sec-fetch-site')));
        if (($site === 'cross-site' || $site === 'same-site') && $r->header('origin') === null) {
            return HttpReply::error(403, 'Cross-site request refused.');
        }
        return null;
    }

    /**
     * A request body must be JSON; null when it is, or when nothing was sent. The runtime
     * parses form and multipart bodies itself and hands over an empty body, so their
     * Content-Type is refused even then.
     */
    public function checkBody(HttpRequest $r): ?HttpReply
    {
        if ($r->body === '' && $r->header('content-type') === null) {
            return null;
        }
        $type = strtolower(trim(explode(';', (string) $r->header('content-type'), 2)[0]));
        if ($type === 'application/json' || preg_match('#^application/[a-z0-9.+-]+\+json$#', $type) === 1) {
            return null;
        }
        return HttpReply::error(415, 'Request body must be sent as Content-Type: application/json.');
    }

    public function hostAllowed(string $host): bool
    {
        $name = self::hostName($host);
        if ($name === '') {
            return false;
        }
        return in_array($name, self::LOOPBACK, true) || in_array('*', $this->hosts, true) || in_array($name, $this->hosts, true);
    }

    private function originAllowed(string $origin, ?string $host): bool
    {
        $normalized = self::origin($origin);
        if ($normalized === '') {
            return false; // "null" (sandboxed frames, file:) or garbage
        }
        if (in_array($normalized, $this->origins, true)) {
            return true;
        }
        // same origin: the page this server rendered (scheme may differ behind a TLS proxy)
        $authority = substr($normalized, strpos($normalized, '://') + 3);
        return $host !== null && $authority === strtolower(trim($host));
    }

    /** `Example.COM.:8080` → `example.com`, `[::1]:80` → `::1`; '' when malformed. */
    private static function hostName(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '*') {
            return '*';
        }
        if (preg_match('/^\[([0-9a-f:.]+)\](?::\d{1,5})?$/', $host, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^([a-z0-9.-]+?)\.?(?::\d{1,5})?$/', $host, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    /** `HTTPS://App.example.com/` → `https://app.example.com`; '' when not an http(s) origin. */
    private static function origin(string $origin): string
    {
        $origin = rtrim(strtolower(trim($origin)), '/');
        return preg_match('#^https?://(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(:\d{1,5})?$#', $origin) === 1 ? $origin : '';
    }

    /** @return list<string> */
    private static function list(string|false $value): array
    {
        return $value === false ? [] : array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }
}
