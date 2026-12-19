# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Security
- The HTTP server could be driven by any web page open in the browser of the
  person running it. It checked neither `Host` nor `Origin` and parsed a
  `text/plain` body as JSON, so a page could start crawl, LLM and
  `execute_js` jobs and call the MCP tools (CSRF), and read the answers after
  DNS rebinding. Now, before routing:
  - `Host` must be a loopback name (`localhost`, `127.0.0.1`, `[::1]`, any
    port) or a name in the new `CRAWL_ALLOWED_HOSTS` (`*` allows any);
  - a request with `Origin` passes only from the server's own origin (the
    `/playground` and `/dashboard` pages) or from the new
    `CRAWL_ALLOWED_ORIGINS`;
  - `Sec-Fetch-Site: cross-site` or `same-site` without `Origin` (a link or an
    `<img>` pointing at `/llm/...`) is refused, except on the static pages and
    `/health`;
  - a request body must be `application/json` (or `+json`), otherwise `415`;
    a form or multipart `Content-Type` is refused even though the runtime
    parses those bodies itself.
  Requests without `Origin` (curl, SDKs, MCP clients) work as before, and a
  request with the configured `Authorization: Bearer` token skips the `Host`,
  `Origin` and `Sec-Fetch-Site` checks, so a server exposed with
  `--host 0.0.0.0 --token …` keeps answering by LAN address or DNS name. The
  server also refuses to listen on a non-loopback address without
  `CRAWL_API_TOKEN`, unless `CRAWL_ALLOW_NO_TOKEN=1`. `docker-compose.yml`
  sets that, because it publishes the port on the host's `127.0.0.1` only.
  Without a token, behind a reverse proxy or when another container calls the
  server by name, add that name to `CRAWL_ALLOWED_HOSTS`.
- A crawl with the URL guard (`->urlGuard()`, `UrlGuard::protect()`) follows redirects itself
  since 0.1.6 and set `curlOptions` again on every hop, so credentials passed there
  (`CURLOPT_USERPWD`, `CURLOPT_USERNAME`/`CURLOPT_PASSWORD`, `CURLOPT_XOAUTH2_BEARER`,
  `CURLOPT_COOKIE`, and `Authorization`, `Cookie` or `Proxy-Authorization` lines of
  `CURLOPT_HTTPHEADER`) reached the redirect target, even on another host. Once the chain
  leaves the first request's scheme, host and port, those options are dropped, as curl does
  for its own redirects; `CURLOPT_UNRESTRICTED_AUTH` keeps them, as in curl
  (push-in/pam-team#888).
- Two paths still connected to internal hosts with the URL guard on:
  - `SeoFilter` and `ContentRelevanceFilter` peeked at the `<head>` of
    discovered links through `HeadCache::shared()`, which had no guard. In a
    guarded crawl (`UrlGuard::protect()`), a page could make the crawler GET
    an internal URL and learn whether the filter accepted it. The crawler now
    binds these filters (new `Frontier\NetworkFilter`) to its own transport
    with `HeadCache::forOptions()`: URL guard, curl options, proxies and user
    agent. A filter built with its own `HeadCache` keeps it, so build that
    cache with `HeadCache::forOptions()` to share the crawl's guard.
  - With a guard, `HeadFetcher` (the `/seed` `live_check` and `extract_head`
    probes, the head filters) let curl follow redirects. The hops were not
    pinned: the guard's `CURLOPT_PREREQFUNCTION` refused them only after the
    TCP connection, enough to time an internal port. `HeadFetcher` now follows
    redirects itself, as `Fetcher` does since 0.1.6. Each hop is checked and
    pinned before it connects, `Authorization` and `Cookie` stop at an origin
    change, and `FOLLOWLOCATION` stays off even when `curlOptions` sets it. The
    redirect rules both engines share now live in `Fetch\Redirect`, and the
    `curlOptions` credentials stay in the first origin as for `Fetcher`
    (`CrossOrigin`, push-in/pam-team#888).
- The hops of a guarded redirect chain each got the full timeout, so one
  transfer could take `(maxRedirects + 1) × timeout`. In `Fetcher` and
  `HeadFetcher` they now share it, as one curl transfer following the chain
  would.

## [0.1.6] - 2026-12-18

### Security
- The SSRF guard connected first and checked later: `CURLOPT_PREREQFUNCTION` sees the peer
  address only after the TCP handshake, so a public name resolving to an internal address
  opened (and closed) a connection to it, enough to map open ports by timing through `/md`,
  `/crawl`, the browser endpoints and the MCP tools. `UrlGuard::pin()` now resolves the host
  (A through the system resolver, `/etc/hosts` included, and AAAA), refuses it when any of
  its addresses is not public, and returns `CURLOPT_RESOLVE` with the checked address, so
  curl connects there only and never re-resolves (DNS rebinding). `UrlGuard::protect()`
  makes the crawler's URL guard return these options; the fetcher applies them per
  transfer and, with a guard and no proxy, follows redirects itself so every hop is
  checked and pinned before it connects (303, and 301/302 after a POST, become a GET;
  `Authorization` and cookies are not sent once the chain leaves the original origin).
  The connected-address check stays as a second layer. pushinbr/pam-crawl-browser
  0.1.9 applies the same options to every request of a rendered page (older versions keep
  the connected-address check only).
- `/seed` with `extract_head` or `live_check` (and the MCP `seed` tool) validated the URLs a
  sitemap lists through `HeadFetcher`, which had no guard at all: a public sitemap listing
  internal URLs made the server fetch them and return their `<head>` (title, meta, links,
  JSON-LD). `HeadFetcher::fromOptions()` now carries the crawler's curl options and URL
  guard (new `$curlOptions` and `$urlGuard` constructor arguments), and so does
  `DomainMapper`.
- Webhook deliveries are pinned to the checked address of the webhook host.

## [0.1.5] - 2026-12-09

### Security
- `/screenshot`, `/pdf` and `/execute_js` (and the MCP tools of the same names) checked only the
  URL they were given: a public name resolving to an internal address, a redirect, a
  subresource, a `fetch()` or a WebSocket of the page reached internal services and the cloud
  metadata address. `UrlGuard::protect()` now also sets `Crawler::urlGuard()`, which the
  renderer receives in `RenderOptions::$extra['urlGuard']` and `['guardCurlOptions']`;
  pushinbr/pam-crawl-browser 0.1.4 applies it to every request of the page and keeps Chrome
  off the network. The browser endpoints refuse to run with an older plugin, and composer
  conflicts with `pushinbr/pam-crawl-browser <0.1.4`.
- `UrlGuard::curlOptions()` throws instead of returning no options when curl cannot check the
  connected address (libcurl < 7.80, no `CURLOPT_PREREQFUNCTION`), so the guard no longer
  degrades to the URL text check without notice.

## [0.1.4] - 2026-12-02

### Changed
- Documentation links point to https://pamphp.com. No code changes.

## [0.1.3] - 2026-12-02

### Added
- `examples/`: 28 runnable scripts (Markdown, deep crawls, typed DTOs, schemas, cache, seeding,
  adaptive crawling, workers, PDF, feeds, monitoring, export, LLM extraction/Q&A/learn-once,
  clustering), plus HTTP API and MCP client examples. `pam composer examples` lists them.
- `docs/`: command line, HTTP API and Docker, MCP, LLM, extraction, JavaScript pages,
  crawl4ai mapping, architecture, benchmarks (with chart).
- `Crawler::closeTabs()`.

### Changed
- New README.
- `tab()` sessions now survive across crawls: one shared renderer per process, closed at shutdown.
- Source attributes (`Css`, `XPath`, `JsonLd`, `Meta`, `Embedded`, `PageValue`) can repeat to form fallback chains.

### Fixed
- `SimHash::distance()` looped forever when hashes differed in bit 63 (hung `dedupeContent()`).
- `SchemaGenerator::validate()` counted empty list fields as populated.

## [0.1.2] - 2026-12-02

### Fixed
- YAML test no longer depends on whether ext-yaml is installed (`Yaml::subset()` exposes the built-in parser).

## [0.1.1] - 2026-12-02

### Fixed
- PHPStan outside the PAM runtime: stubs for `Pam\Http\{Server, Request, Response}`.
- Server end-to-end test runs the API on PAM when available.

## [0.1.0] - 2026-12-02

### Added
- crwl CLI parity: `crawl examples`, `crawl config list|get|set|unset` (persistent defaults in
  `$XDG_CONFIG_HOME/pam-crawl/config.json`: LLM provider/token as env reference, verbose, cache
  mode, user agent mode, browser headless/type, JSON ensure ASCII; secrets never printed in full),
  `crawl browser status|start|stop|view|restart`, `crawl cdp`, `crawl profiles create|list|delete`
  and `crawl shrink` (delegated to pushinbr/pam-crawl-browser, install hint and exit 2 without it),
  crawl flags `--render`, `--engine`, `--profile/-p`, `--cdp URL|builtin`, `--[no-]headless` and
  crwl's `-b browser_mode=builtin,cdp_url=,user_data_dir=,headless=,browser_type=`.
- MCP tools `screenshot` (image content), `pdf` (embedded resource) and `execute_js`; legacy
  HTTP+SSE transport (`GET /mcp/sse` + `POST /mcp/messages/?session_id=`) with file-backed,
  bounded session queues shared by all workers; `GET /mcp/ws` answers 501 with the reason.
- Integration suite: `server.php` + webhook receiver under `php -S` (webhook delivery, MCP SSE).
- Concurrent HTTP engine on `curl_multi`: HTTP/2 multiplexing, keep-alive, br/zstd/gzip,
  per-host limits, politeness delay and jitter, adaptive back-off on 429/503, retries with
  `Retry-After`, robots.txt (RFC 9309), proxies with rotation, cookie sessions, downloads
  streamed to disk, TLS certificate capture, realistic user agents with client hints,
  cooperative waiting inside PAM request Fibers.
- HTTP cache on SQLite with conditional revalidation (`ETag` / `Last-Modified`) and crawl4ai cache modes.
- HTML → Markdown converter (GFM tables, code fences with language, citations and references).
- Main-content extraction (`$page->content`), crawl4ai pruning and BM25 filters, LLM filter.
- Links, media, tables (rowspan/colspan grid), metadata, JSON-LD, feeds, JSON and PDF pages.
- Tier-1 hydration data without JavaScript: Next.js (pages and app router flight data),
  Nuxt 2/3 (devalue), Remix, Apollo/Redux and other state globals.
- Typed extraction into PHP objects with attributes, crawl4ai JSON CSS/XPath schemas,
  regex extraction with the crawl4ai pattern library, chunking strategies.
- LLM layer (OpenAI-compatible, Anthropic, Gemini): extraction, schema generation with
  validation, learn-once extraction, table extraction, question answering.
- Deep crawling (BFS, DFS, best-first) with URL filters and scorers, sitemap seeding,
  URL seeder (sitemap + Common Crawl), link preview, domain mapper, adaptive crawler.
- Change monitoring with diffs, near-duplicate detection (SimHash), JSONL/CSV export, stats.
- Embeddings client (`Llm\Embeddings`: OpenAI-compatible, Ollama, LM Studio, vLLM, Gemini;
  batching, retries, bounded LRU cache, cosine helpers), crawl4ai `CosineStrategy`
  (`Extract\CosineExtraction`, SciPy-compatible hierarchical clustering in `Text\Hierarchical`)
  and the adaptive crawler's `embedding` strategy.
- C4A-Script compiler (`Script\C4a`), `Crawler::script()` and `--c4a`.
- Crawler Hub (`Hub\Hub`, `#[AsCrawler]`) with a built-in `article` crawler.
- Server: `/playground`, `/dashboard` (`/monitor`), `/metrics?format=json`, `GET /ask`,
  `POST /screenshot`, `POST /pdf`, `POST /execute_js` (browser plugin; 501 without it).
- Dockerfile (multi-stage, non-root, healthcheck) and docker-compose with a `browser` profile.
