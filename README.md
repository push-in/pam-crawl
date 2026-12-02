<div align="center">

# PAM Crawl

### Fast, browserless web crawling for PHP: clean Markdown for LLMs, typed extraction, deep crawls.

[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](https://github.com/push-in/pam)
[![PAM Runtime](https://img.shields.io/badge/runtime-PAM-20C997)](https://github.com/push-in/pam)
[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-crawl?color=25c2a0)](https://packagist.org/packages/pushinbr/pam-crawl)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-crawl/ci.yml?branch=main&label=CI)](https://github.com/push-in/pam-crawl/actions)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

**Markdown · fit/BM25 content · typed DTO extraction · deep crawl · HTTP cache · CLI · HTTP API · MCP**

[Start here](#start-here) · [Features](#whats-included) · [CLI](#cli) · [Server](#server) · [MCP](#mcp) · [From crawl4ai](#coming-from-crawl4ai)

</div>

A re-implementation of the ideas of [crawl4ai](https://github.com/unclecode/crawl4ai)
without a browser: HTTP/2 multiplexed `curl_multi`, a streaming frontier, lazy
per-page parsing and bounded memory. Pages that need JavaScript to render are
out of scope; everything else (docs, blogs, shops, news, server-rendered and
hydrated apps) comes back as Markdown, links, media, tables, JSON-LD and typed
objects. It runs best on PAM (persistent workers keep connections, caches and
compiled extraction plans warm) and also on plain PHP 8.5.

## Start here

### 1. Install PAM

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://github.com/push-in/pam/releases/latest/download/install.sh | sh

pam doctor
```

### 2. Create your project and install the library

```bash
mkdir my-crawler && cd my-crawler
pam composer init --no-interaction
pam composer require pushinbr/pam-crawl:^0.1
```

### 3. Create `crawl.php`

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Page;

// One page -> clean Markdown for an LLM
$page = Crawl::url('https://www.php.net/manual/en/function.array-map.php')->get();
echo $page->content->raw, "\n";                // main content only (crawl4ai fit_markdown)
echo $page->markdown(focus: 'callback'), "\n"; // BM25: only the sections about the query

// A docs section, 32 requests in flight, streamed as pages complete
Crawl::site('https://www.php.net/manual/en/')
    ->only('/manual/en/*')
    ->depth(2)->limit(20)
    ->concurrency(32)
    ->cache()                                  // ./.cache/pam-crawl.sqlite, ETag revalidation
    ->each(function (Page $p): void {
        printf("%d %-60s %5d words\n", $p->status, $p->url, $p->wordCount);
    });
```

### 4. Run it

```bash
pam crawl.php
```

## What's included

| | |
| --- | --- |
| **Fluent API** | `Crawl::url()`, `::urls(iterable)`, `::site()`, `::html()`; `get()`, `stream()`, `each()`, `all()`. Immutable builders, nothing runs until a terminal call. |
| **Content** | `$page->markdown` (full), `$page->content` (fit), `markdown(focus:)` (BM25), `filter(new PruningFilter())`, citations, `selector()`, `target()`, `exclude()`. |
| **Data** | `links`, `images`, `videos`, `tables` (CSV/Markdown), `meta`, `jsonLd`, `embedded` (Next/Nuxt/Remix hydration). |
| **Extraction** | Attribute-driven DTOs with fallback chains; crawl4ai CSS/XPath JSON schemas; LLM extraction and Q&A (`Pam\Crawl\Llm`). |
| **Deep crawl** | BFS / DFS / best-first, `only`/`except` globs, keyword scoring, sitemap seeding, robots.txt, per-host politeness and back-off. |
| **Discovery** | `UrlSeeder` (sitemaps, Common Crawl, BM25 over `<head>`), `DomainMapper`, `AdaptiveCrawler` (crawl until a query is answered). |
| **Cache** | SQLite HTTP cache with conditional revalidation; modes mirror crawl4ai `CacheMode`. |
| **Semantic** | `Llm\Embeddings` (OpenAI-compatible, Ollama, LM Studio, vLLM, Gemini; batched, LRU-cached), `CosineExtraction` (crawl4ai `CosineStrategy`), adaptive crawling with the `embedding` strategy. |
| **Automation** | C4A-Script (crawl4ai's browser DSL) compiled to the same JavaScript: `->script($c4a)`, `--c4a file.c4a`. Runs in the optional browser plugin. |
| **Hub** | `Hub::get('article')->run($url)`: named, ready-made crawlers, discovered from `#[AsCrawler]` classes. |
| **Interfaces** | `pam crawl` CLI (crwl-compatible), crawl4ai-compatible HTTP API with playground and dashboard, MCP server, Docker image. |
| **Scale** | `->workers(8)->map(fn (Page $p) => ...)` spreads fetching, parsing and extraction over CPU cores (pcntl), streaming results back. |
| **Beyond crawl4ai** | Change monitoring with diffs (`Watch\Watcher`), near-duplicate skipping (`dedupeContent()`), cookie sessions (`session()`), per-URL options (`when()`), PDFs and downloads streamed to disk, RSS/Atom and JSON pages, TLS certificates, realistic user agents with client hints, bot-wall detection with proxy retry and a `fallback()` fetcher, JSONL/CSV export, live `Stats`. |

### JavaScript pages

Most "JavaScript sites" do not need a browser. PAM Crawl climbs a ladder and stops at
the first rung that gets the content:

1. **Hydration data, no JS** — `$page->embedded` reads the state the server already
   shipped in the HTML (Next.js pages and app router flight data, Nuxt 2/3, Remix,
   Apollo/Redux and other state globals).
2. **The JSON APIs behind the page** — `$page->api()` (`src/Discover/ApiDiscovery.php`)
   finds and verifies the endpoints the app calls: Next.js `/_next/data`, Nuxt
   `_payload.json`, Gatsby `page-data`, WordPress REST, Shopify `.json`, and endpoints
   mined from the JS bundles. GET only; names that look like side effects
   (logout, delete, checkout...) are skipped.
3. **`->render()`** (`RenderMode::Auto`, the default mode): plain HTTP first; the browser
   plugin renders only app shells (`$page->isShell`), bot walls and hosts learned to
   need JS. Lightpanda by default, Chrome when screenshots, PDF or MHTML are requested.
4. **`->browser()`** renders every page, like crawl4ai.

Measured: `quotes.toscrape.com/js/` is detected as a shell and rendered in 1.9 s with
Lightpanda (3.2 s with Chrome); Lightpanda uses about 42 MB PSS for 8 tabs against
about 469 MB for Chrome. On the CLI: `--render [auto|always]`, `--engine`, `--profile`,
`--cdp` (see [CLI](#cli)).

### LLM

`Pam\Crawl\Llm` talks to OpenAI-compatible APIs, Anthropic, Gemini and Ollama
(`provider: 'ollama/qwen2.5:7b'`): extraction, schema generation with validation,
learn-once extraction, tables and cited Q&A. For Ollama the client uses Ollama's native
`/api/chat` and sizes `num_ctx` to each prompt automatically; the OpenAI-compatible
endpoint silently truncates prompts to the server's default context. Verified live with
`qwen2.5:7b` on a GPU: LLM extraction returned 19/19 items, schema generation was valid
on the first pass, and Q&A answered with citations. Defaults come from
`CRAWL_LLM_PROVIDER` / `CRAWL_LLM_TOKEN` (or `crawl config set DEFAULT_LLM_PROVIDER ...`).

### Typed extraction

```php
use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\{Absolute, Css, Item};

#[Item('tr.athing')]
final class Story
{
    public function __construct(
        #[Css('.titleline > a')] public string $title,
        #[Css('.titleline > a', attr: 'href'), Absolute] public string $url,
        #[Css('.rank')] public ?string $rank = null,
    ) {}
}

$stories = Crawl::url('https://news.ycombinator.com/')->get()->extractAll(Story::class);
```

Several attributes on one property form a fallback chain, e.g.
`#[Css('.price'), JsonLd('offers.price', type: 'Product'), Money] public int $priceCents`.

### Embeddings and semantic clustering

```php
use Pam\Crawl\Extract\CosineExtraction;
use Pam\Crawl\Llm\{Config, Embeddings};

$emb = new Embeddings(new Config('ollama/nomic-embed-text'));   // or 'openai/text-embedding-3-small', 'gemini/text-embedding-004'
[$a, $b] = $emb->embedMany(['cats purr', 'kittens meow']);    // batched, cached (bounded LRU)
echo Embeddings::cosine($a, $b);

// crawl4ai CosineStrategy: chunks -> embeddings -> hierarchical clustering (ward/average/complete)
$blocks = new CosineExtraction($emb, semanticFilter: 'pricing', maxDist: 0.2, linkageMethod: 'ward')
    ->extract(Crawl::url('https://example.com/pricing')->get());
// [['index' => 1, 'tags' => ['plan', 'seats', 'month'], 'content' => '...'], ...]
```

Clustering is a port of SciPy's `linkage` + `fcluster(criterion="distance")` (same labels
for the same distances). Tags are each cluster's most distinctive terms (crawl4ai uses a
Reuters topic classifier).

Adaptive crawling can measure coverage semantically, like crawl4ai's `EmbeddingStrategy`:
an LLM expands the query into variations, pages are embedded, links are ranked by how
much they close the remaining gaps, and the crawl stops on irrelevance or a validated plateau.

```php
use Pam\Crawl\Adaptive\{AdaptiveCrawler, Config};
use Pam\Crawl\Llm\Config as Llm;

$adaptive = new AdaptiveCrawler(new Config(strategy: 'embedding', maxPages: 15,
    embeddingLlmConfig: new Llm('ollama/nomic-embed-text'), queryLlmConfig: new Llm('ollama/qwen2.5:3b')));
$state = $adaptive->digest('https://docs.python.org/3/library/asyncio.html', 'task cancellation timeout');
echo $adaptive->confidence(), ' ', $state->metrics['stopped_reason'] ?? '';
```

### C4A-Script

crawl4ai's browser-automation DSL compiles to the same JavaScript crawl4ai generates and
runs in the renderer (`pushinbr/pam-crawl-browser`):

```php
$page = Crawl::url('https://example.com/login')->script(<<<'C4A'
    PROC login
      SET `#user` $user
      SET `#pass` "hunter2"
      CLICK `button[type=submit]`
    ENDPROC
    SETVAR user = "me@example.com"
    IF (EXISTS `.cookie-banner`) THEN CLICK `.accept`
    WAIT `#user` 10
    login
    REPEAT (SCROLL DOWN 500, 3)
    C4A)->get();
```

Commands: `GO RELOAD BACK FORWARD WAIT CLICK DOUBLE_CLICK RIGHT_CLICK MOVE DRAG SCROLL TYPE
CLEAR SET PRESS KEY_DOWN KEY_UP EVAL SETVAR IF/THEN/ELSE (EXISTS, NOT, `js`) REPEAT
PROC/ENDPROC USE "file.c4a"` and `#` comments. `Pam\Crawl\Script\C4a::compile($script)`
never throws: it returns `success`, `jsCode` and crawl4ai-style errors (codes E001-E006/E999,
line, column, source line, suggestions; `formattedMessage()` for terminals). `->script()`
throws `Script\CompileError` with the same details.

### Crawler Hub

```php
use Pam\Crawl\Hub\{AsCrawler, Crawler, Hub};

$article = Hub::get('article')->run('https://blog.example.com/post');
// title, author(s), published/modified (ISO 8601), description, image, site_name, keywords,
// body (main content as Markdown), word_count, sources (json-ld | og | meta | page per field)

#[AsCrawler('docs', description: 'Docs page as Markdown')]
final class DocsCrawler implements Crawler
{
    public function run(string $url, array $options = []): array
    {
        return ['markdown' => Crawl::url($url)->get()->content->raw];
    }
}
Hub::names();   // ['article', 'docs', ...]: built-ins plus every loaded #[AsCrawler] class
```

## Using it outside PAM

The library, the CLI and the MCP server run on any PHP 8.5 with `ext-curl`,
`ext-dom` and `ext-mbstring` (PHP-FPM, Laravel, Symfony, cron, CLI):

```bash
composer require pushinbr/pam-crawl:^0.1
php vendor/bin/crawl https://example.com -o md
php -S 127.0.0.1:11235 vendor/pushinbr/pam-crawl/server.php   # HTTP API, development
```

Under PHP-FPM, use `server.php` as the front controller (or call
`Pam\Crawl\Server\Bootstrap::handleGlobals()` from a route). PAM adds persistent
workers, warm HTTP/2 connections and `pam start` clustering.

## CLI

Inside a PAM project (a `pam.json` manifest, e.g. created by `pam init`) the package
registers `pam crawl`; anywhere else use `pam vendor/bin/crawl` or `php vendor/bin/crawl`
with the same arguments. Data goes to
stdout, progress (`-v`) and errors to stderr. Exit codes: `0` ok, `1` crawl
failed, `2` usage error.

```bash
pam crawl https://example.com -o md                         # Markdown
pam crawl https://example.com -o md-fit -f bm25 --query "pricing"
pam crawl https://docs.example.com --deep-crawl bfs --max-pages 50 --only '/docs/*' -o jsonl -O docs.jsonl -v
cat urls.txt | pam crawl -o jsonl --concurrency 64 > pages.jsonl
pam crawl https://news.ycombinator.com --extract-class 'App\Story' -o json   # uses ./vendor/autoload.php
pam crawl https://shop.example.com -s schema.json -o json   # crawl4ai CSS/XPath schema
pam crawl https://example.com -q "What is this page about?" # needs LLM_PROVIDER / API key
pam crawl seed example.com --pattern '*/blog/*' -n 500
pam crawl map example.com --source sitemap+cc
pam crawl adaptive https://docs.example.com -q "rate limits" --max-pages 20
pam crawl adaptive https://docs.example.com -q "rate limits" --strategy embedding --llm ollama/qwen2.5:3b
pam crawl https://example.com/login --c4a login.c4a -o md   # C4A-Script (browser plugin)
pam crawl https://app.example.com --render                  # render only pages that need JS (plugin)
pam crawl https://app.example.com --render always --engine chrome --no-headless
pam crawl options                                           # every -c key
pam crawl examples                                          # more examples
```

`-c key=value,...` accepts our option names and crawl4ai `CrawlerRunConfig` /
`BrowserConfig` names (`css_selector`, `page_timeout`, `cache_mode`...). Of the
browser settings, `browser_mode=builtin`, `cdp_url`, `user_data_dir`, `headless` and
`browser_type` are honoured (they turn rendering on); the rest are accepted and
ignored. `-C`/`-B`/`-e`/`-f` take crwl-style YAML or JSON files.

### Settings (`crawl config`)

Like crwl's global settings, stored in `$XDG_CONFIG_HOME/pam-crawl/config.json`
(`~/.config/pam-crawl/config.json`, mode 0600; `CRAWL_CONFIG_FILE` overrides the path)
and applied as defaults to every `crawl` run (flags and environment variables win):

```bash
pam crawl config list
pam crawl config set CACHE_MODE use                         # bypass | use | refresh
pam crawl config set DEFAULT_LLM_PROVIDER ollama/qwen2.5:7b
pam crawl config set DEFAULT_LLM_PROVIDER_TOKEN env:OPENAI_API_KEY   # a reference, read at run time
pam crawl config get verbose
pam crawl config unset USER_AGENT_MODE
```

Keys: `DEFAULT_LLM_PROVIDER`, `DEFAULT_LLM_PROVIDER_TOKEN` (secret: never printed in
full; prefer `env:NAME`), `VERBOSE`, `BROWSER_HEADLESS`, `BROWSER_TYPE`
(`auto|chromium|lightpanda`), `CACHE_MODE`, `USER_AGENT_MODE` (`default|random|mobile`),
`JSON_ENSURE_ASCII`.

### Browsers, profiles and CDP (browser plugin)

These commands are implemented by `pushinbr/pam-crawl-browser`; without it they print
the install hint and exit `2`.

```bash
pam crawl browser start [--port 9222] [--no-headless]      # persistent builtin Chrome (CDP)
pam crawl browser status|stop|restart
pam crawl browser view [--url URL] [--open]                 # CDP/DevTools URLs; --open shows a window
pam crawl https://example.com --cdp builtin                 # or -b browser_mode=builtin
pam crawl https://example.com --cdp ws://host:9222/devtools/browser/...   # any CDP endpoint (wss:// too)
pam crawl cdp [--port 9222] [-d DIR] [--headless] [--incognito]   # standalone CDP browser until q
pam crawl profiles create github                            # visible Chrome: log in, press Enter
pam crawl profiles list | delete NAME [--force]
pam crawl https://github.com/settings --profile github -o md
pam crawl shrink github --level aggressive --dry-run        # light | medium | aggressive | minimal
```

The builtin browser keeps its profile in `~/.local/share/pam-crawl/builtin-browser` and
its PID, port and websocket URL in `state.json` there; `stop` signals only that saved
PID, after checking it is still Chrome on that profile. Profiles live in
`~/.local/share/pam-crawl/profiles/<name>` (`$XDG_DATA_HOME` respected) with a portable
`storage_state.json` of their cookies. `shrink` keeps exactly what crawl4ai keeps per
level (cookies, local storage, IndexedDB...) and deletes caches and history.

### Global CLI (like crawl4ai's `crwl`)

```bash
pam composer global require pushinbr/pam-crawl     # or: composer global require pushinbr/pam-crawl
export PATH="$(pam composer global config bin-dir --absolute):$PATH"
crawl https://example.com -o markdown
```

`crawl` runs on PAM (`#!/usr/bin/env pam`). Without PAM, use
`php "$(composer global config bin-dir --absolute)/crawl" ...`.

## Server

The server runs on the PAM runtime's built-in HTTP server (persistent workers,
no framework dependency) and speaks crawl4ai's request/response shapes.

```bash
pam crawl serve --port 11235                                # one worker
pam crawl serve --workers 4 --token secret                  # PAM cluster (pam start)
CRAWL_HOST=0.0.0.0 pam start vendor/pushinbr/pam-crawl/server.php --workers 4
```

| Endpoint | Body / query | Returns |
| --- | --- | --- |
| `POST /crawl` | `{urls[1..100], crawler_config?, browser_config?, options?, include_html?}` | `{success, results[], server_processing_time_s}` |
| `POST /crawl/stream` | same | NDJSON, one result per line, then `{"status":"completed"}` |
| `POST /md` | `{url, f: fit\|raw\|bm25\|pruning\|llm, q?, c?}` | `{url, filter, query, cache, markdown, success}` |
| `POST /html` | `{url}` | `{html, url, success}` (cleaned, schema-ready) |
| `POST /extract` | `{url, schema}` or `{url, dto, each?}` | `{success, url, data}` |
| `POST /seed` | `{domain, limit?, pattern?, source?, query?}` | `{success, domain, count, urls[]}` |
| `POST /crawl/job` · `GET /crawl/job/{id}` | crawl body + `webhook_config` | `202 {task_id}` · `{status, result\|error}` |
| `POST /llm/job` · `GET /llm/job/{id}` · `GET /llm/{url}?q=` | `{url, q, schema?}` | LLM answer / extraction |
| `POST /mcp` | JSON-RPC 2.0 | MCP (streamable HTTP, JSON responses) |
| `GET /mcp/sse` · `POST /mcp/messages/?session_id=` | JSON-RPC 2.0 | MCP legacy HTTP+SSE transport (crawl4ai's) |
| `POST /screenshot` · `POST /pdf` | `{url, screenshot_wait_for?, wait_for_images?}` · `{url}` | `{success, screenshot}` · `{success, pdf}` (base64) |
| `POST /execute_js` | `{url, scripts[]}` | crawl result + `js_execution_result` |
| `GET /ask` | `?query=&context_type=doc\|code\|all&score_ratio=0.5&max_results=20` | BM25 hits over this package's README and code |
| `GET /playground` · `GET /dashboard` (`/monitor`) | | interactive request builder · live stats |
| `GET /health` · `GET /metrics` · `GET /schema` | `?format=json` on metrics | status · Prometheus text or JSON · option reference |

`/playground` and `/dashboard` are single self-contained pages (no CDN, no build step,
light/dark). The dashboard polls `/metrics?format=json` every 2 s only while its tab is
visible. `/screenshot`, `/pdf` and `/execute_js` need the browser plugin
(`pam composer require pushinbr/pam-crawl-browser`) and answer `501` with that hint
without it.

Safety defaults: optional bearer token (`CRAWL_API_TOKEN`; `/health`, `/playground`
and `/dashboard` stay public and carry no data); private, loopback, link-local and metadata addresses are refused, and
the connected peer IP is re-checked on every transfer, redirects and deep-crawl
links included (`CRAWL_ALLOW_PRIVATE=1` to disable); 1 MiB request bodies, 100
URLs, 100 pages, depth 5 and a 120 s deadline per request; jobs run in detached
processes with a bounded, TTL-pruned store shared by all workers. Every limit
has a `CRAWL_*` variable (see `src/Server/Bootstrap.php`).

## Docker

The image ships the PAM runtime (official installer), poppler-utils for PDFs and the
package, and runs `pam start server.php` as a non-root user on port 11235 (crawl4ai's
port). It is about 250 MB.

```bash
docker build -t pam-crawl .
docker run -d -p 127.0.0.1:11235:11235 -e CRAWL_API_TOKEN=secret pam-crawl
curl localhost:11235/health                                  # then open /playground

docker compose up -d                                         # resource-limited service with healthcheck
docker compose --profile browser up -d crawl-browser         # Chromium + pushinbr/pam-crawl-browser on :11236
```

Environment: `CRAWL_API_TOKEN` (bearer auth), `CRAWL_WORKERS` (default 2),
`CRAWL_MAX_PAGES/URLS/DEPTH/CONCURRENCY`, `CRAWL_DEADLINE`, `CRAWL_CACHE`,
`CRAWL_ALLOW_PRIVATE`, and LLM keys (`LLM_PROVIDER`, `OPENAI_API_KEY`,
`ANTHROPIC_API_KEY`, `GEMINI_API_KEY`...). State and metrics live in the `/data` volume.
Pin the runtime with `--build-arg PAM_VERSION=v2.2.27`.

## MCP

```bash
pam crawl mcp            # stdio, for Claude Desktop / Claude Code / any MCP client
```

```json
{ "mcpServers": { "crawl": { "command": "pam", "args": ["crawl", "mcp"] } } }
```

Tools: `md`, `html`, `crawl`, `links`, `seed`, `extract` (CSS/XPath schema), `ask`
(when an LLM is configured), and `screenshot` (PNG image content), `pdf` (embedded PDF
resource) and `execute_js` (script results + Markdown), which need the browser plugin and
otherwise return an error result with the install hint.

Transports on the HTTP server:

| Transport | Endpoint | Notes |
| --- | --- | --- |
| Streamable HTTP | `POST /mcp` | JSON responses, `Mcp-Session-Id` on `initialize` |
| HTTP+SSE (legacy, crawl4ai's) | `GET /mcp/sse`, `POST /mcp/messages/?session_id=` | the stream first sends an `endpoint` event, then every response as a `message` event; POSTs answer `202` |
| WebSocket | `GET /mcp/ws` | not available (`501`), see below |

```json
{ "mcpServers": { "crawl": { "url": "http://127.0.0.1:11235/mcp/sse" } } }
```

SSE sessions are file-backed queues in `CRAWL_STATE_DIR/mcp`, so the POST can land on
any PAM worker: bounded by `CRAWL_MCP_MAX_SESSIONS` (64), `CRAWL_MCP_MAX_QUEUED` (256
messages per session) and `CRAWL_MCP_SSE_TTL` (900 s per stream; the PAM request
timeout is raised to cover it), and a session whose stream stops polling for 30 s is
pruned. The stream waits with `Pam\Async\delay`, so one worker serves the stream and the
POSTs concurrently; on plain PHP use PHP-FPM or `PHP_CLI_SERVER_WORKERS>=2` with
`php -S`. `CRAWL_MCP=0` disables MCP.

Why no `/mcp/ws`: the PAM runtime does support RFC 6455 WebSockets (`Pam\WS\Server`),
but it upgrades only on its own `/ws` route and frames every message in its event
envelope (`{"event", "data", "id"}`), while MCP's WebSocket transport sends raw JSON-RPC
frames on a path of its choosing. Serving it would need the runtime to hand raw frames
to PHP; until then the streamable HTTP and SSE transports cover every MCP client.

## Coming from crawl4ai

| crawl4ai | pam-crawl |
| --- | --- |
| `AsyncWebCrawler().arun(url)` | `Crawl::url($url)->get()` |
| `arun_many(urls, config)` | `Crawl::urls($urls)->stream()` |
| `result.markdown.raw_markdown` / `.fit_markdown` | `$page->markdown->raw` / `$page->content->raw` |
| `BM25ContentFilter(user_query=q)` | `$page->markdown(focus: $q)` or `->filter(new Bm25Filter($q))` |
| `PruningContentFilter()` | `->filter(new PruningFilter())` |
| `css_selector` / `target_elements` / `excluded_tags` | `->selector()` / `->target()` / `->excludeTags()` |
| `BFSDeepCrawlStrategy(max_depth, max_pages)` | `Crawl::site($url)->depth(3)->limit(100)` |
| `BestFirstCrawlingStrategy(url_scorer=KeywordRelevanceScorer)` | `->prioritize(Score::keywords('a', 'b'))` |
| `URLPatternFilter` / `DomainFilter` | `->only('/docs/*')` / `->filterUrls(Filter::domains([...]))` |
| `CacheMode.ENABLED` / `BYPASS` | `->cache()` / `->cacheMode(CacheMode::Bypass)` |
| `JsonCssExtractionStrategy(schema)` | `Schema::fromArray($schema)->extract($page)` |
| Pydantic model + `LLMExtractionStrategy` | `#[Css]`/`#[JsonLd]` DTOs, or `LlmExtraction` |
| `AsyncUrlSeeder` / `DomainMapper` | `UrlSeeder::for($domain)` / `DomainMapper::for($domain)` |
| `CosineStrategy(semantic_filter, linkage_method="ward")` | `new CosineExtraction($embeddings, semanticFilter: ..., linkageMethod: 'ward')` |
| `AdaptiveConfig(strategy="embedding")` | `new Adaptive\Config(strategy: 'embedding', ...)` |
| `get_text_embeddings(texts, llm_config)` | `(new Llm\Embeddings($config))->embedMany($texts)` |
| `c4a_compile(script)` / `C4A_SCRIPT` | `Script\C4a::compile($script)` / `->script($c4a)` |
| `CrawlerHub.get("name")` | `Hub::get('name')` |
| `crwl URL -o markdown` | `pam crawl URL -o markdown` |
| `crwl config list\|get\|set`, `crwl examples` | `pam crawl config list\|get\|set`, `pam crawl examples` |
| `crwl browser start\|stop\|status\|view\|restart`, `crwl cdp` | same commands (browser plugin) |
| `crwl profiles create\|list\|delete`, `crwl shrink`, `crwl URL -p profile` | same commands, `pam crawl URL --profile NAME` |
| Docker server on `:11235` (`/playground`, `/dashboard`) | `pam crawl serve` or the Docker image (same port and endpoints) |
| `/mcp/sse`, `/mcp/messages/` | the same endpoints, `POST /mcp`, or `pam crawl mcp` (stdio); no `/mcp/ws` |

The core is browserless: JavaScript execution, screenshots, PDFs and C4A-Script need
the optional `pushinbr/pam-crawl-browser` plugin (without it `js_code`, `wait_for`,
`screenshot`... are ignored by the API). Client-rendered pages are flagged (`$page->isShell`); their data is often still available through
`$page->embedded`, and `->fallback(fn (string $url) => ...)` can hand them to any
renderer you run elsewhere.

## Testing

```bash
pam composer install
pam vendor/bin/phpunit      # or: php vendor/bin/phpunit (PHP 8.5)
```

The unit suite is offline (raw HTML fixtures, fake LLM and embedding transports, a fake
renderer, C4A goldens generated by crawl4ai's compiler, SciPy clustering goldens). The
integration suite starts `server.php` and a webhook receiver under `php -S` on
127.0.0.1 and free ports: it checks `/crawl/job` webhook delivery and the MCP SSE
transport end to end, then stops both servers by their own process handles.

## Architecture

```text
 CLI (pam crawl)    HTTP API (server.php, Docker)    MCP (stdio, POST /mcp)
        \                  |                        /
         Api\Service: validation, SSRF guard, limits, crawl4ai shapes
                           |
   Crawl / Crawler ── fluent, immutable crawl definition
                           |
   Frontier (BFS/DFS/best-first, filters, scorers, sitemap seeds)
                           |
   Fetcher (curl_multi, HTTP/2, per-host politeness, retries, robots, SQLite cache)
                           |
   Page (lazy) ── Markdown · fit/BM25 filters · links · media · tables · JSON-LD
                  · typed DTOs · schemas · LLM extraction and Q&A
                  · embeddings · cosine clustering · Hub crawlers
   Renderer (optional plugin) ── js / C4A-Script · screenshots · PDF
```

## Benchmarks

460 real pages (books.toscrape.com, docs.python.org, quotes.toscrape.com) mirrored
to a local nginx, so the network is not the bottleneck. Every page goes through
Markdown, fit Markdown, links, images and metadata. crawl4ai 0.9.6 with
`PruningContentFilter`; whole process tree measured (Chromium included).
Linux, Core Ultra 9 185H, PAM 2.2.27 (PHP 8.5).

| Tool | Pages/s | Wall time | Peak RAM | CPU time |
| --- | ---: | ---: | ---: | ---: |
| **pam-crawl**, 8 workers (`->workers(8)->map()`) | **448** | 1.0 s | 418 MB | 4.1 s |
| **pam-crawl**, 1 process, concurrency 16 | **141–152** | 3.0 s | **94 MB** | **3.1 s** |
| pam-crawl on plain PHP (no PAM) | 144 | 3.2 s | 93 MB | 3.2 s |
| crawl4ai, `AsyncHTTPCrawlerStrategy`, concurrency 16 | 7.9 | 58 s | 525 MB | 60.8 s |
| crawl4ai, default browser strategy, concurrency 16 | 6.3 | 71 s | 3,774 MB | 153 s |

On one core that is ~18× the throughput of crawl4ai's HTTP mode and ~22× its
browser mode, with ~20× less CPU per page. Reproduce with `bench/pam_bench.php`,
`bench/c4a_bench.py` and `bench/monitor.py`; raw results are in
[`bench/results-2026-12-02.jsonl`](bench/results-2026-12-02.jsonl).

## Responsible use

Respect robots.txt (`->respectRobots()`, `--robots`), keep per-host concurrency
and delays polite, and follow each site's terms of service.

## License

Open source under the [Apache License 2.0](LICENSE). See [NOTICE](NOTICE).

This product includes software developed by UncleCode (https://x.com/unclecode) as part of the Crawl4AI project (https://github.com/unclecode/crawl4ai).
