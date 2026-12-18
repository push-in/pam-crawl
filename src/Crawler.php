<?php

declare(strict_types=1);

namespace Pam\Crawl;

use Pam\Crawl\Cache\Cache;
use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Cache\SqliteCache;
use Pam\Crawl\Content\Filter as ContentFilter;
use Pam\Crawl\Fetch\Fetcher;
use Pam\Crawl\Fetch\IterableSource;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Source;
use Pam\Crawl\Frontier\Filter;
use Pam\Crawl\Frontier\Frontier;
use Pam\Crawl\Frontier\NetworkFilter;
use Pam\Crawl\Frontier\Plan;
use Pam\Crawl\Frontier\Scope;
use Pam\Crawl\Frontier\Scorer;
use Pam\Crawl\Frontier\Strategy;
use Pam\Crawl\Frontier\UrlFilter;
use Pam\Crawl\Render\DivertingSource;
use Pam\Crawl\Render\Renderer;
use Pam\Crawl\Render\RenderMode;
use Pam\Crawl\Render\RenderOptions;
use Pam\Crawl\Render\VirtualScroll;
use Pam\Crawl\Seed\Sitemap;

/**
 * Immutable, fluent crawl definition. Nothing happens until a terminal method
 * (get / stream / each / all / extract / extractAll / markdown) is called.
 */
/** @implements \IteratorAggregate<int, Page> */
final class Crawler implements \IteratorAggregate
{
    /** @var array<string, SqliteCache> one handle per cache file for the worker's lifetime */
    private static array $caches = [];
    private int $workers = 1;
    private ?Renderer $renderer = null;
    /** set on the copy stream() runs once its NetworkFilters are bound to this crawl's transport */
    private bool $networkBound = false;
    /** Factory class looked up when rendering is requested without an explicit renderer. */
    private static ?Renderer $sessionRenderer = null;
    private static string $defaultRenderer = 'Pam\\Crawl\\Browser\\BrowserRenderer';

    /**
     * @param iterable<string|Request> $seeds
     */
    public function __construct(
        private readonly iterable $seeds,
        private readonly Options $options = new Options(),
        private readonly ?Plan $plan = null,
        private readonly ?Cache $cache = null,
        /** @var list<\Closure(Page): void> */
        private readonly array $hooks = [],
        /** @var (\Closure(string): ?string)|null */
        private readonly ?\Closure $fallback = null,
        private readonly int $blockedRetries = 0,
        /** @var list<array{\Pam\Crawl\Frontier\UrlFilter, \Closure(self): self}> */
        private readonly array $rules = [],
    ) {
    }

    // ---- transport -------------------------------------------------------

    public function concurrency(int $total, ?int $perHost = null): self
    {
        return $this->set(['concurrency' => max(1, $total), 'perHost' => max(1, $perHost ?? $this->options->perHost)]);
    }

    public function perHost(int $connections): self
    {
        return $this->set(['perHost' => max(1, $connections)]);
    }

    /** Minimum seconds between requests to the same host. */
    public function delay(float $seconds): self
    {
        return $this->set(['delay' => max(0.0, $seconds)]);
    }

    public function timeout(float $seconds, ?float $connect = null): self
    {
        return $this->set(['timeout' => $seconds, 'connectTimeout' => $connect ?? min($seconds, $this->options->connectTimeout)]);
    }

    public function retries(int $retries): self
    {
        return $this->set(['retries' => max(0, $retries)]);
    }

    public function maxBytes(int $bytes): self
    {
        return $this->set(['maxBytes' => $bytes]);
    }

    public function userAgent(string $userAgent): self
    {
        return $this->set(['userAgent' => $userAgent]);
    }

    /** @param array<string, string> $headers */
    public function headers(array $headers): self
    {
        return $this->set(['headers' => $headers + $this->options->headers]);
    }

    public function header(string $name, string $value): self
    {
        return $this->headers([$name => $value]);
    }

    /** @param array<string, string> $cookies */
    public function cookies(array $cookies): self
    {
        return $this->set(['cookies' => $cookies + $this->options->cookies]);
    }

    /** One proxy, or several to rotate round-robin ("http://user:pass@host:port", "socks5://..."). */
    public function proxy(string ...$proxies): self
    {
        return $this->set(['proxies' => array_values($proxies)]);
    }

    public function insecure(): self
    {
        return $this->set(['verifyTls' => false]);
    }

    public function respectRobots(bool $respect = true): self
    {
        return $this->set(['respectRobots' => $respect]);
    }

    public function post(string $body, string $contentType = 'application/x-www-form-urlencoded'): self
    {
        return $this->set(['method' => 'POST', 'body' => $body, 'headers' => ['content-type' => $contentType] + $this->options->headers]);
    }

    public function allowFiles(bool $allow = true): self
    {
        return $this->set(['allowFiles' => $allow]);
    }

    /** Stream non-text responses (PDF, images, archives, attachments) to a directory instead of skipping them. */
    public function downloads(string $directory, int $maxBytes = 512 * 1024 * 1024): self
    {
        return $this->set(['downloadsPath' => $directory, 'maxDownloadBytes' => $maxBytes]);
    }

    /** Capture the TLS certificate of each new connection (`$page->certificate`). */
    public function certificate(bool $capture = true): self
    {
        return $this->set(['certificate' => $capture]);
    }

    /**
     * Realistic random user agent(s) with matching client hints; rotate per request when $rotate > 1.
     * @param 'desktop'|'mobile'|null $device
     */
    public function randomUserAgent(?string $device = null, int $rotate = 1): self
    {
        if ($rotate > 1) {
            return $this->set(['userAgents' => \Pam\Crawl\Fetch\UserAgent::pool($rotate, $device)]);
        }
        return $this->set(['userAgent' => \Pam\Crawl\Fetch\UserAgent::random($device), 'userAgents' => []]);
    }

    /** Random extra delay (0..seconds) per request to the same host, to look less mechanical. */
    public function jitter(float $seconds): self
    {
        return $this->set(['jitter' => max(0.0, $seconds)]);
    }

    /** Accept any content type (PDFs, images...) instead of text/HTML/JSON/XML only. */
    public function anyContentType(): self
    {
        return $this->set(['acceptTypes' => []]);
    }

    /** @param array<int, mixed> $options raw curl options applied to every transfer (last wins) */
    public function curlOptions(array $options): self
    {
        return $this->set(['curlOptions' => array_replace($this->options->curlOptions, $options)]);
    }

    /**
     * URL check for every request a rendered page makes (redirects, subresources, fetch()):
     * the renderer fetches them through it with the crawl's curl options, and the browser
     * reaches nothing by itself (pushinbr/pam-crawl-browser 0.1.4+). Api\UrlGuard::protect()
     * sets it.
     *
     * @param (\Closure(string): mixed)|null $guard throws \InvalidArgumentException for a refused URL
     */
    public function urlGuard(?\Closure $guard): self
    {
        return $this->set(['urlGuard' => $guard]);
    }

    // ---- cache -----------------------------------------------------------

    /**
     * Persistent HTTP cache with conditional revalidation.
     * cache() uses ./.cache/pam-crawl.sqlite; cache(false) disables it.
     */
    public function cache(string|bool $path = true, ?float $ttl = null, CacheMode $mode = CacheMode::Enabled): self
    {
        if ($path === false) {
            return $this->set(['cachePath' => null, 'cacheMode' => CacheMode::Disabled]);
        }
        $file = $path === true ? (getcwd() ?: '.') . '/.cache/pam-crawl.sqlite' : $path;
        return $this->set(['cachePath' => $file, 'cacheMode' => $mode, 'cacheTtl' => $ttl ?? $this->options->cacheTtl]);
    }

    public function cacheMode(CacheMode $mode): self
    {
        return $this->set(['cacheMode' => $mode]);
    }

    public function withCache(Cache $cache): self
    {
        return $this->carry(new self($this->seeds, $this->options, $this->plan, $cache, $this->hooks, $this->fallback, $this->blockedRetries, $this->rules));
    }

    // ---- content ---------------------------------------------------------

    /** Restrict everything (markdown, links, media) to matching elements (crawl4ai css_selector). */
    public function selector(string $css): self
    {
        return $this->set(['selector' => $css]);
    }

    /** Build Markdown only from matching elements, keep links/media from the whole page (crawl4ai target_elements). */
    public function target(string ...$css): self
    {
        return $this->set(['target' => implode(', ', $css)]);
    }

    public function excludeTags(string ...$tags): self
    {
        return $this->set(['excludeTags' => [...$this->options->excludeTags, ...$tags]]);
    }

    public function exclude(string $css): self
    {
        $current = $this->options->excludeSelector;
        return $this->set(['excludeSelector' => $current === null ? $css : $current . ', ' . $css]);
    }

    public function excludeExternalLinks(bool $exclude = true): self
    {
        return $this->set(['excludeExternalLinks' => $exclude]);
    }

    public function excludeSocialLinks(bool $exclude = true): self
    {
        return $this->set(['excludeSocialLinks' => $exclude]);
    }

    public function excludeDomains(string ...$domains): self
    {
        return $this->set(['excludeDomains' => [...$this->options->excludeDomains, ...$domains]]);
    }

    public function excludeExternalImages(bool $exclude = true): self
    {
        return $this->set(['excludeExternalImages' => $exclude]);
    }

    public function wordThreshold(int $words): self
    {
        return $this->set(['wordThreshold' => $words]);
    }

    public function keepForms(): self
    {
        return $this->set(['removeForms' => false]);
    }

    public function withoutImages(): self
    {
        return $this->set(['includeImages' => false]);
    }

    public function withoutLinks(): self
    {
        return $this->set(['includeLinks' => false]);
    }

    /** Content filter used for `$page->markdown` (default: none) and `$page->content` (default: pruning). */
    public function filter(ContentFilter $filter): self
    {
        return $this->set(['filter' => $filter]);
    }

    // ---- deep crawl ------------------------------------------------------

    public function depth(int $maxDepth): self
    {
        return $this->deep(['maxDepth' => max(0, $maxDepth)]);
    }

    public function limit(int $maxPages): self
    {
        return $this->deep(['maxPages' => max(1, $maxPages)]);
    }

    /** Follow only URLs matching any pattern ("/docs/*", "*.html", "^https://x\.com/a/\d+$"). */
    public function only(string ...$patterns): self
    {
        return $this->addFilter(Filter::patterns(...$patterns));
    }

    public function except(string ...$patterns): self
    {
        return $this->addFilter(Filter::patterns(...$patterns)->not());
    }

    public function filterUrls(UrlFilter ...$filters): self
    {
        $self = $this;
        foreach ($filters as $f) {
            $self = $self->addFilter($f);
        }
        return $self;
    }

    /** Crawl highest-scoring links first (best-first strategy). */
    public function prioritize(Scorer $scorer, float $threshold = -INF): self
    {
        return $this->deep(['scorer' => $scorer, 'strategy' => Strategy::BestFirst, 'scoreThreshold' => $threshold]);
    }

    public function strategy(Strategy $strategy): self
    {
        return $this->deep(['strategy' => $strategy]);
    }

    public function scope(Scope $scope): self
    {
        return $this->deep(['scope' => $scope]);
    }

    public function includeSubdomains(): self
    {
        return $this->scope(Scope::Domain);
    }

    public function followExternal(): self
    {
        return $this->scope(Scope::Anywhere);
    }

    /** Also seed the frontier from robots.txt / sitemap.xml. */
    public function sitemap(bool $use = true): self
    {
        return $this->deep(['sitemap' => $use]);
    }

    public function ignoreQueryStrings(): self
    {
        return $this->deep(['stripQuery' => true]);
    }

    // ---- hooks -----------------------------------------------------------

    /** Called for every page before it is yielded (crawl4ai after_request hook). */
    public function onPage(callable $hook): self
    {
        return $this->carry(new self($this->seeds, $this->options, $this->plan, $this->cache, [...$this->hooks, \Closure::fromCallable($hook)], $this->fallback, $this->blockedRetries, $this->rules));
    }

    /**
     * When a page is blocked by a bot wall, retry it through the next proxy (needs ->proxy() with
     * several entries) up to $retries times (crawl4ai max_retries x proxy list).
     */
    public function retryBlocked(int $retries = 2): self
    {
        return $this->carry(new self($this->seeds, $this->options, $this->plan, $this->cache, $this->hooks, $this->fallback, max(0, $retries), $this->rules));
    }

    /**
     * Last resort for blocked/failed pages: your own fetcher returns HTML (a scraping API,
     * a browser service...). crawl4ai fallback_fetch_function.
     * @param callable(string $url): ?string $fetch
     */
    public function fallback(callable $fetch): self
    {
        return $this->carry(new self($this->seeds, $this->options, $this->plan, $this->cache, $this->hooks, \Closure::fromCallable($fetch), $this->blockedRetries, $this->rules));
    }

    /**
     * Content options for matching URLs only (crawl4ai url_matcher + per-URL configs):
     *   ->when('/blog/*', fn (Crawler $c) => $c->target('article'))
     * Transport options (concurrency, proxies...) stay global.
     * @param callable(self): self $configure
     */
    public function when(string|\Pam\Crawl\Frontier\UrlFilter $pattern, callable $configure): self
    {
        $filter = is_string($pattern) ? Filter::patterns($pattern) : $pattern;
        return $this->carry(new self($this->seeds, $this->options, $this->plan, $this->cache, $this->hooks, $this->fallback, $this->blockedRetries, [...$this->rules, [$filter, \Closure::fromCallable($configure)]]));
    }

    /**
     * Skip pages whose main content is a near-duplicate (SimHash distance <= $bits) of one already
     * yielded — print views, tracking variants, mirrored paths. Memory: 8 bytes per unique page.
     */
    public function dedupeContent(int $bits = 3): self
    {
        $seen = [];
        return $this->onPage(static function (Page $page) use (&$seen, $bits): void {
            if (!$page->ok || !$page->response->isHtml()) {
                return;
            }
            $hash = $page->simhash;
            foreach ($seen as $other) {
                if (\Pam\Crawl\Text\SimHash::distance($hash, $other) <= $bits) {
                    $page->markDuplicate();
                    return;
                }
            }
            $seen[] = $hash;
        });
    }

    /** Persist cookies across all requests (and runs, when a file is given): log in once, crawl authenticated. */
    public function session(?string $cookieJarFile = null): self
    {
        return $this->set(['cookieJar' => $cookieJarFile ?? '']);
    }

    public function excludeInternalLinks(bool $exclude = true): self
    {
        return $this->set(['excludeInternalLinks' => $exclude]);
    }

    public function excludeAllImages(bool $exclude = true): self
    {
        return $this->set(['excludeAllImages' => $exclude]);
    }

    /** Flatten inline formatting to plain text (crawl4ai only_text). */
    public function onlyText(bool $only = true): self
    {
        return $this->set(['onlyText' => $only]);
    }

    public function keepAttributes(string ...$attributes): self
    {
        return $this->set(['keepAttributes' => array_values(array_unique([...$this->options->keepAttributes, ...$attributes]))]);
    }

    public function keepDataAttributes(bool $keep = true): self
    {
        return $this->set(['keepDataAttributes' => $keep]);
    }

    // ---- rendering (JavaScript, screenshots...) ---------------------------

    /**
     * Use a JavaScript renderer. Auto (default): HTTP first, render only app shells,
     * bot walls and hosts learned to need it. Always: render everything (crawl4ai default).
     * Without $renderer, pushinbr/pam-crawl-browser is used when installed.
     */
    public function render(?Renderer $renderer = null, RenderMode $mode = RenderMode::Auto): self
    {
        $next = $this->set(['renderMode' => $mode]);
        $next->renderer = $renderer ?? $this->renderer;
        return $next;
    }

    /** Render every page in a browser (crawl4ai default behaviour). */
    public function browser(?Renderer $renderer = null): self
    {
        return $this->render($renderer, RenderMode::Always);
    }

    /** @param callable(RenderOptions): RenderOptions $change */
    public function renderOptions(callable $change): self
    {
        return $this->set(['render' => $change($this->options->render)]);
    }

    /** JavaScript to run in the page after load (crawl4ai js_code). */
    public function js(string ...$code): self
    {
        return $this->renderWith(['js' => [...$this->options->render->js, ...array_values($code)]]);
    }

    /**
     * Browser automation in C4A-Script (crawl4ai's DSL), compiled to JavaScript and
     * appended to the page scripts. Throws Script\CompileError (line, column,
     * suggestions) when the script does not compile.
     *
     *   ->script("WAIT `#login` 5\nSET `#user` \"me\"\nCLICK `button[type=submit]`")
     *
     * @param ?string $root directory `USE "file.c4a"` includes resolve against (default: cwd)
     */
    public function script(string $c4a, ?string $root = null): self
    {
        return $this->js(...\Pam\Crawl\Script\C4a::js($c4a, $root));
    }

    /** Wait for "css:selector", "js:() => condition" or a bare CSS selector (crawl4ai wait_for). */
    public function waitFor(string $condition, float $timeout = 30.0): self
    {
        return $this->renderWith(['waitFor' => $condition, 'waitForTimeout' => $timeout]);
    }

    /** 'domcontentloaded' | 'load' | 'networkidle' */
    public function waitUntil(string $event): self
    {
        return $this->renderWith(['waitUntil' => $event]);
    }

    /** Scroll to the bottom to trigger lazy loading (crawl4ai scan_full_page). */
    public function scrollFullPage(float $delay = 0.2, ?int $maxSteps = null): self
    {
        return $this->renderWith(['scanFullPage' => true, 'scrollDelay' => $delay, 'maxScrollSteps' => $maxSteps]);
    }

    public function virtualScroll(string $container, int $count = 10, string $by = 'container_height', float $wait = 0.5): self
    {
        return $this->renderWith(['virtualScroll' => new VirtualScroll($container, $count, $by, $wait)]);
    }

    public function screenshot(bool $fullPage = true): self
    {
        return $this->renderWith(['screenshot' => true, 'fullPageScreenshot' => $fullPage]);
    }

    /** Print the rendered page to PDF ($page->pdfBytes). */
    public function capturePdf(): self
    {
        return $this->renderWith(['pdf' => true]);
    }

    public function captureMhtml(): self
    {
        return $this->renderWith(['mhtml' => true]);
    }

    public function captureNetwork(): self
    {
        return $this->renderWith(['captureNetwork' => true]);
    }

    public function captureConsole(): self
    {
        return $this->renderWith(['captureConsole' => true]);
    }

    public function viewport(int $width, int $height, float $scale = 1.0, bool $mobile = false): self
    {
        return $this->renderWith(['viewport' => [$width, $height], 'deviceScaleFactor' => $scale, 'mobile' => $mobile]);
    }

    /** 'chrome', 'lightpanda' or a CDP websocket URL (ws://host:port/devtools/browser/...). */
    public function engine(string $engine): self
    {
        return $this->renderWith(['engine' => $engine]);
    }

    /** Hide automation fingerprints, dismiss overlays/consent banners, act like a user (crawl4ai magic). */
    public function magic(): self
    {
        return $this->renderWith(['stealth' => true, 'removeOverlays' => true, 'removeConsentPopups' => true, 'simulateUser' => true]);
    }

    /** Block resource types in the browser: image, media, font, stylesheet, script, xhr, other. */
    public function blockResources(string ...$types): self
    {
        return $this->renderWith(['blockResources' => array_values($types)]);
    }

    /**
     * Keep one browser tab across calls (crawl4ai session_id): log in, click, then crawl.
     * The renderer behind tabs is shared by the whole process (a PAM worker keeps it warm)
     * and closed at shutdown, or explicitly with Crawler::closeTabs().
     */
    public function tab(string $sessionId): self
    {
        return $this->renderWith(['sessionId' => $sessionId]);
    }

    /** Close the shared renderer that holds tab() sessions. */
    public static function closeTabs(): void
    {
        self::$sessionRenderer?->close();
        self::$sessionRenderer = null;
    }

    /** @param array<string, mixed> $changes */
    private function renderWith(array $changes): self
    {
        $next = $this->set(['render' => $this->options->render->with($changes)]);
        return $next;
    }

    // ---- terminals -------------------------------------------------------

    /** @return \Generator<int, Page> pages as they complete (not in input order) */
    public function stream(): \Generator
    {
        if (!$this->networkBound) {
            $bound = $this->withNetworkFilters();
            $bound->networkBound = true;
            if ($bound !== $this) {
                yield from $bound->stream();
                return;
            }
        }
        $cache = $this->cache ?? $this->openCache();
        $fetcher = new Fetcher($this->options, $cache);
        $frontier = null;
        if ($this->plan !== null) {
            $seeds = [];
            foreach ($this->seeds as $seed) {
                $seeds[] = $seed instanceof Request ? $seed->url : $seed;
            }
            $frontier = new Frontier($this->plan, $seeds);
            if ($this->plan->sitemap) {
                foreach ($seeds as $seed) {
                    foreach (Sitemap::urls($seed, $this->options, limit: $this->plan->maxPages * 2) as $url) {
                        $frontier->add($url);
                    }
                }
            }
            $source = $frontier;
        } else {
            $source = new IterableSource($this->seeds, $this->options->method, $this->options->body);
        }

        $mode = $this->options->render->requiresBrowser() ? RenderMode::Always : $this->options->renderMode;
        $renderOptions = $this->browserOptions();
        $renderer = $mode === RenderMode::Never ? null : $this->resolveRenderer($mode);
        $variants = [];
        $finish = function (Page $page) use ($frontier): ?Page {
            $frontier?->discover($page);
            foreach ($this->hooks as $hook) {
                $hook($page);
            }
            return $page->duplicate ? null : $page;
        };

        try {
            if ($renderer !== null && $mode === RenderMode::Always) {
                $tabs = $this->options->render->extra['tabs'] ?? null;
                $batch = max(1, is_int($tabs) ? $tabs : min(8, $this->options->concurrency));
                while (true) {
                    $requests = [];
                    while (count($requests) < $batch && ($request = $source->next()) !== null) {
                        $requests[] = $request;
                    }
                    if ($requests === []) {
                        return;
                    }
                    foreach ($renderer->render($requests, $renderOptions) as $response) {
                        $page = $finish(new Page($response, $this->optionsFor($response->request->url, $variants)));
                        if ($page !== null) {
                            yield $page;
                        }
                    }
                }
            }

            // HTTP first; hosts that turned out to need JavaScript go straight to the renderer
            $auto = $renderer !== null ? [$renderer, new DivertingSource($source)] : null;
            while (true) {
                foreach ($fetcher->run($auto !== null ? $auto[1] : $source) as $response) {
                    $page = new Page($response, $this->optionsFor($response->request->url, $variants));
                    if (!$page->ok && ($page->blocked || $response->error !== null) && ($this->blockedRetries > 0 || $this->fallback !== null)) {
                        $page = $this->recover($page, $fetcher);
                    }
                    if ($auto !== null && self::needsRender($page)) {
                        $auto[1]->learn($response->request->host());
                        foreach ($auto[0]->render([$response->request], $renderOptions) as $rendered) {
                            $candidate = new Page($rendered, $this->optionsFor($rendered->request->url, $variants));
                            // a failed render never replaces a page HTTP did fetch
                            if ($candidate->ok || !$page->ok) {
                                $page = $candidate;
                            }
                        }
                    }
                    $page = $finish($page);
                    if ($page !== null) {
                        yield $page;
                    }
                }
                if ($auto === null || !$auto[1]->hasDiverted()) {
                    return;
                }
                foreach ($auto[0]->render($auto[1]->drain(), $renderOptions) as $response) {
                    $page = $finish(new Page($response, $this->optionsFor($response->request->url, $variants)));
                    if ($page !== null) {
                        yield $page;
                    }
                }
                // rendered pages may have queued new links: run another HTTP pass
            }
        } finally {
            if ($renderer !== null && $this->renderer === null && $renderer !== self::$sessionRenderer) {
                $renderer->close(); // we created it, we close it
            }
        }
    }

    /**
     * Render options plus the crawl's transport settings, so a renderer browses with
     * the same identity: extra['userAgent'|'userAgents'|'headers'|'cookies'|'proxy'|
     * 'downloadsPath'|'verifyTls'|'timeout'|'tabs'], plus 'urlGuard' and 'guardCurlOptions'
     * when a URL guard is set. Keys the caller already set win.
     */
    private function browserOptions(): RenderOptions
    {
        $o = $this->options;
        return $o->render->with(['extra' => $o->render->extra + [
            'userAgent' => $o->userAgent,
            'userAgents' => $o->userAgents,
            'headers' => $o->headers,
            'cookies' => $o->cookies,
            'proxy' => $o->proxies[0] ?? null,
            'downloadsPath' => $o->downloadsPath,
            'verifyTls' => $o->verifyTls,
            'timeout' => $o->timeout,
            'tabs' => max(1, min(8, $o->concurrency)),
        ] + ($o->urlGuard !== null ? ['urlGuard' => $o->urlGuard, 'guardCurlOptions' => $o->curlOptions] : [])]);
    }

    /** A page that plain HTTP could not really read. */
    private static function needsRender(Page $page): bool
    {
        if (!$page->response->isHtml() || $page->response->file !== null) {
            return false;
        }
        return $page->isShell || $page->blocked;
    }

    private function resolveRenderer(RenderMode $mode): ?Renderer
    {
        if ($this->renderer !== null) {
            return $this->renderer;
        }
        // tab() sessions must outlive a single crawl (crawl4ai keeps them for the crawler's
        // lifetime): share one renderer per process, closed at shutdown
        $session = $this->options->render->sessionId !== null;
        if ($session && self::$sessionRenderer !== null) {
            return self::$sessionRenderer;
        }
        $default = self::$defaultRenderer;
        $factory = [$default, 'fromOptions'];
        if (class_exists($default) && is_callable($factory)) {
            $renderer = \call_user_func($factory, $this->browserOptions());
            if ($renderer instanceof Renderer) {
                if ($session) {
                    self::$sessionRenderer = $renderer;
                    register_shutdown_function(static function (): void {
                        self::$sessionRenderer?->close();
                        self::$sessionRenderer = null;
                    });
                }
                return $renderer;
            }
        }
        if ($mode === RenderMode::Always) {
            throw new \RuntimeException('Browser features (js, waitFor, screenshot, pdf...) need a renderer: pam composer require pushinbr/pam-crawl-browser, or pass one to ->render($renderer).');
        }
        return null; // Auto without a renderer: plain HTTP, pages stay flagged ($page->isShell)
    }

    public function getIterator(): \Generator
    {
        return $this->stream();
    }

    /** First page (for a single URL). */
    public function get(): Page
    {
        foreach ($this->stream() as $page) {
            return $page;
        }
        throw new \RuntimeException('Nothing to crawl.');
    }

    /** @return list<Page> */
    public function all(): array
    {
        return iterator_to_array($this->stream(), false);
    }

    /** @param callable(Page): mixed $callback  return false to stop early */
    /**
     * Run $fn for every page across N worker processes and stream back its return values.
     * Fetching, parsing, Markdown and extraction all scale with CPU cores; results must
     * be serializable. Without ext-pcntl (or with $workers = 1) it runs inline.
     * Deep crawls (site()) need one shared frontier and always run inline.
     *
     *   foreach (Crawl::urls($urls)->workers(8)->map(fn (Page $p) => $p->content->raw) as $md) { ... }
     *
     * @template T
     * @param callable(Page): T $fn
     * @return \Generator<int, T>
     */
    public function map(callable $fn, ?int $workers = null, int $batch = 64): \Generator
    {
        $fn = \Closure::fromCallable($fn);
        $workers ??= $this->workers;
        if ($this->plan !== null || $workers <= 1) {
            foreach ($this->stream() as $page) {
                yield $fn($page);
                $page->free();
            }
            return;
        }
        $self = $this;
        $work = static function (array $batch) use ($self, $fn): \Generator {
            foreach ((new self($batch, $self->options, null, $self->cache, $self->hooks, $self->fallback, $self->blockedRetries, $self->rules))->stream() as $page) {
                yield $fn($page);
                $page->free();
            }
        };
        yield from \Pam\Crawl\Parallel\Pool::map($this->seeds, $work, $workers, $batch, static function (): void {
            Fetcher::resetShared();
            self::$caches = []; // SQLite handles must not cross fork()
        });
    }

    private function carry(self $next): self
    {
        $next->workers = $this->workers;
        $next->renderer = $this->renderer;
        return $next;
    }

    /** Default number of worker processes used by map(); 0 = one per CPU core. */
    public function workers(int $workers = 0): self
    {
        $clone = clone $this;
        $clone->workers = $workers > 0 ? $workers : \Pam\Crawl\Parallel\Pool::cores();
        return $clone;
    }

    public function each(callable $callback): int
    {
        $count = 0;
        foreach ($this->stream() as $page) {
            ++$count;
            if ($callback($page) === false) {
                break;
            }
            $page->free();
        }
        return $count;
    }

    public function markdown(bool $fit = false): string
    {
        $page = $this->get();
        return $fit ? $page->content->raw : $page->markdown->raw;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    public function extract(string $class): ?object
    {
        return $this->get()->extract($class);
    }

    /**
     * Items from every crawled page.
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    public function extractAll(string $class, ?string $each = null): array
    {
        $out = [];
        foreach ($this->stream() as $page) {
            if ($page->ok) {
                array_push($out, ...$page->extractAll($class, $each));
            }
            $page->free();
        }
        return $out;
    }

    public function options(): Options
    {
        return $this->options;
    }

    // ---- internals -------------------------------------------------------

    /** @param array<string, mixed> $changes */
    private function set(array $changes): self
    {
        return $this->carry(new self($this->seeds, $this->options->with($changes), $this->plan, $this->cache, $this->hooks, $this->fallback, $this->blockedRetries, $this->rules));
    }

    /** @param array<string, mixed> $changes */
    private function deep(array $changes): self
    {
        $plan = ($this->plan ?? new Plan(filters: Crawl::defaultFilters()))->with($changes);
        return $this->carry(new self($this->seeds, $this->options, $plan, $this->cache, $this->hooks, $this->fallback, $this->blockedRetries, $this->rules));
    }

    /**
     * Filters that fetch candidates themselves (NetworkFilter) bound to this crawl's transport, so
     * their requests go through its URL guard; $this when there is nothing to bind.
     */
    private function withNetworkFilters(): self
    {
        $bind = fn (UrlFilter $filter): UrlFilter => $filter instanceof NetworkFilter ? $filter->forCrawl($this->options) : $filter;
        $filters = $this->plan === null ? [] : array_map($bind, $this->plan->filters);
        $rules = array_map(static fn (array $rule): array => [$bind($rule[0]), $rule[1]], $this->rules);
        if (($this->plan === null || $filters === $this->plan->filters) && $rules === $this->rules) {
            return $this;
        }
        $plan = $this->plan?->with(['filters' => $filters]);
        return $this->carry(new self($this->seeds, $this->options, $plan, $this->cache, $this->hooks, $this->fallback, $this->blockedRetries, $rules));
    }

    private function addFilter(UrlFilter $filter): self
    {
        return $this->deep(['filters' => [...($this->plan->filters ?? Crawl::defaultFilters()), $filter]]);
    }

    /** @param array<int, Options> $variants */
    private function optionsFor(string $url, array &$variants): Options
    {
        if ($this->rules === []) {
            return $this->options;
        }
        $candidate = new \Pam\Crawl\Frontier\Candidate($url, 0);
        foreach ($this->rules as $i => [$filter, $configure]) {
            if ($filter->accepts($candidate)) {
                return $variants[$i] ??= $configure(new self([], $this->options))->options;
            }
        }
        return $this->options;
    }

    private function recover(Page $page, Fetcher $fetcher): Page
    {
        $request = $page->response->request;
        for ($attempt = 0; $page->blocked && $attempt < $this->blockedRetries && count($this->options->proxies) > 1; ++$attempt) {
            // the fetcher rotates proxies round-robin on every request
            foreach ($fetcher->run(new IterableSource([new Request($request->url, $request->method, $request->body, $request->headers, $request->depth, $request->parent, $request->score, $request->meta)])) as $response) {
                $page = new Page($response, $this->options);
            }
        }
        if (!$page->ok && $this->fallback !== null) {
            try {
                $html = ($this->fallback)($request->url);
            } catch (\Throwable) {
                $html = null;
            }
            if (is_string($html) && $html !== '') {
                $response = new \Pam\Crawl\Fetch\Response($request, $request->url, 200, ['content-type' => ['text/html; charset=utf-8'], 'x-pam-crawl-source' => ['fallback']], $html, 0.0);
                $page = new Page($response, $this->options);
            }
        }
        return $page;
    }

    private function openCache(): ?Cache
    {
        $path = $this->options->cachePath;
        if ($path === null || $this->options->cacheMode === CacheMode::Disabled) {
            return null;
        }
        return self::$caches[$path] ??= new SqliteCache($path);
    }
}
