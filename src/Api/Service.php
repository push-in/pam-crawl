<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Content\Bm25Filter;
use Pam\Crawl\Content\Filter;
use Pam\Crawl\Content\PruningFilter;
use Pam\Crawl\Crawler;
use Pam\Crawl\Extract\Source;
use Pam\Crawl\Page;
use Pam\Crawl\Render\Renderer;

/**
 * The operations shared by the HTTP server and the MCP server: every input is
 * validated (URL guard, limits) and every output is a plain array or string.
 */
final class Service
{
    public const string VERSION = '0.1.3';

    /** @var list<string> */
    public private(set) array $ignored = [];
    public private(set) bool $truncated = false;
    /** @var (\Closure(Page): void)|null called for every fetched page (metrics) */
    public ?\Closure $observer = null;
    /** renderer for /screenshot, /pdf and /execute_js (null = pushinbr/pam-crawl-browser when installed) */
    public ?Renderer $renderer = null;

    /** present in pushinbr/pam-crawl-browser 0.1.4+, which applies the URL guard to every request of a page */
    private const string GUARDED_RENDERER = 'Pam\\Crawl\\Browser\\GuardedNetwork';

    public const string BROWSER_HINT = 'Browser rendering is not installed: run `pam composer require pushinbr/pam-crawl-browser` (Chrome/Chromium or Lightpanda) or use the Docker `browser` profile.';

    /** @param list<string> $dtoNamespaces allowed namespace prefixes for `dto` extraction (empty = any class with extraction attributes) */
    public function __construct(
        public readonly UrlGuard $guard = new UrlGuard(),
        public readonly Limits $limits = new Limits(),
        private readonly ?string $cachePath = null,
        private readonly array $dtoNamespaces = [],
        /** where URL seeding may cache (null = the seeder default, ./.cache/seeder) */
        private readonly ?string $stateDir = null,
    ) {
    }

    public static function fromEnv(): self
    {
        $cache = getenv('CRAWL_CACHE');
        return new self(
            UrlGuard::fromEnv(),
            Limits::fromEnv(),
            is_string($cache) && $cache !== '' && $cache !== '0' ? ($cache === '1' ? sys_get_temp_dir() . '/pam-crawl-cache.sqlite' : $cache) : null,
            Value::strings((string) getenv('CRAWL_DTO_NAMESPACES')),
            \Pam\Crawl\Server\Bootstrap::stateDir(),
        );
    }

    /**
     * @param mixed $urls a URL or a list of URLs (untrusted input)
     * @return list<string>
     */
    public function validateUrls(mixed $urls): array
    {
        if (is_string($urls)) {
            $urls = [$urls];
        }
        if (!is_array($urls) || $urls === [] || !array_is_list($urls)) {
            throw new \InvalidArgumentException('urls must be a non-empty list of URLs.');
        }
        if (count($urls) > $this->limits->maxUrls) {
            throw new \InvalidArgumentException("urls accepts at most {$this->limits->maxUrls} entries.");
        }
        $out = [];
        foreach ($urls as $i => $url) {
            if (!is_string($url)) {
                throw new \InvalidArgumentException("urls[{$i}] must be a string.");
            }
            try {
                $out[] = $this->guard->check($url);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException(count($urls) > 1 ? "urls[{$i}]: {$e->getMessage()}" : $e->getMessage(), 0, $e);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $urls already validated
     * @param array<string, mixed> $options
     */
    public function crawler(array $urls, array $options = []): Crawler
    {
        $l = $this->limits;
        [$crawler, $ignored] = Config::build($urls, $options, $l->maxPages, $l->maxDepth, min(10, $l->maxPages));
        $this->ignored = array_values(array_filter($ignored, static fn (string $k): bool => !Config::isBrowserOnly($k)));
        $o = $crawler->options();
        if ($o->concurrency > $l->maxConcurrency) {
            $crawler = $crawler->concurrency($l->maxConcurrency, min($o->perHost, $l->maxConcurrency));
        }
        if ($this->cachePath !== null && $o->cachePath === null && $o->cacheMode !== CacheMode::Disabled) {
            $crawler = $crawler->cache($this->cachePath, mode: $o->cacheMode);
        } elseif ($this->cachePath === null && $o->cachePath !== null) {
            // callers may not choose files on the server
            $crawler = $crawler->cache(false);
        }
        return $this->guard->protect($crawler);
    }

    /**
     * Pages as crawl4ai-shaped arrays, stopping at the deadline.
     * @param list<string> $urls already validated
     * @param array<string, mixed> $options
     * @param (\Closure(Page): void)|null $observe
     * @return \Generator<int, array<string, mixed>>
     */
    public function crawl(array $urls, array $options = [], bool $html = false, ?\Closure $observe = null): \Generator
    {
        $this->truncated = false;
        $includeHtml = $html || Value::bool($options['include_html'] ?? $options['html'] ?? false);
        unset($options['include_html'], $options['html']);
        $fit = isset($options['fit_filter']) ? Config::filter($options['fit_filter']) : null;
        unset($options['fit_filter']);
        $crawler = $this->crawler($urls, $options);
        $stop = microtime(true) + $this->limits->deadline;
        $observe ??= $this->observer;
        foreach ($crawler->stream() as $page) {
            if ($observe !== null) {
                $observe($page);
            }
            yield Result::fromPage($page, $includeHtml, $fit);
            $page->free();
            if (microtime(true) > $stop) {
                $this->truncated = true;
                break;
            }
        }
    }

    /** @param array<string, mixed> $options */
    public function page(string $url, array $options = []): Page
    {
        $url = $this->guard->check($url);
        $page = $this->crawler([$url], array_diff_key($options, ['depth' => 1, 'max_pages' => 1, 'strategy' => 1, 'deep_crawl_strategy' => 1]))->get();
        if ($this->observer !== null) {
            ($this->observer)($page);
        }
        return $page;
    }

    /**
     * crawl4ai /md: f = fit | raw | bm25 | pruning | llm.
     * @param array<string, mixed> $options
     */
    public function markdown(string $url, string $f = 'fit', ?string $q = null, string $c = '0', array $options = []): string
    {
        if (!in_array($f, ['fit', 'raw', 'bm25', 'pruning', 'llm'], true)) {
            throw new \InvalidArgumentException('f must be one of fit, raw, bm25, pruning, llm.');
        }
        if ($this->cachePath !== null && !isset($options['cache_mode'])) {
            $options['cache_mode'] = $c === '1' ? 'enabled' : 'write_only';
        }
        $page = $this->okPage($url, $options);
        $q = $q !== null && trim($q) !== '' ? $q : null;
        return match ($f) {
            'raw' => $page->markdown->raw,
            'fit' => $page->content->raw, // crawl4ai: fit ignores q (use bm25 or llm to focus)
            'bm25' => $page->markdown(filter: new Bm25Filter($q)),
            'pruning' => $page->markdown(filter: new PruningFilter()),
            'llm' => Integrations::llmMarkdown($page, $q),
        };
    }

    /** Cleaned, schema-ready HTML (crawl4ai /html). */
    public function html(string $url): string
    {
        return $this->okPage($url)->cleanedHtml;
    }

    /**
     * @param array<string, mixed>|null $schema crawl4ai CSS/XPath schema
     * @param array<string, mixed> $options
     */
    public function extract(string $url, ?array $schema = null, ?string $dto = null, ?string $each = null, array $options = []): mixed
    {
        if (($schema === null) === ($dto === null)) {
            throw new \InvalidArgumentException('Provide exactly one of schema or dto.');
        }
        if ($dto !== null) {
            $class = $this->dtoClass($dto);
            $page = $this->okPage($url, $options);
            return Result::plain($page->extractAll($class, $each));
        }
        if ($schema === null) {
            throw new \InvalidArgumentException('Provide exactly one of schema or dto.');
        }
        if (!Integrations::schema()) {
            throw new Unavailable('Schema extraction (Pam\\Crawl\\Extract\\Schema) is not installed in this build.');
        }
        return Result::plain(Integrations::schemaExtract($this->okPage($url, $options), $schema));
    }

    /** @return array{internal: list<mixed>, external: list<mixed>} */
    public function links(string $url, bool $internalOnly = false): array
    {
        $links = $this->okPage($url)->links;
        $data = Result::plain($links);
        $internal = is_array($data) && is_array($data['internal'] ?? null) ? array_values($data['internal']) : [];
        $external = is_array($data) && is_array($data['external'] ?? null) ? array_values($data['external']) : [];
        return ['internal' => $internal, 'external' => $internalOnly ? [] : $external];
    }

    /**
     * @param array<string, mixed> $options limit, pattern, source...
     * @return list<array<string, mixed>>
     */
    public function seed(string $domain, array $options = []): array
    {
        $domain = trim($domain);
        $site = str_contains($domain, '://') ? $domain : 'https://' . $domain;
        $this->guard->check($site);
        $options['limit'] = max(1, min(Value::toInt($options['limit'] ?? 1000), 50_000));
        unset($options['cache_dir']); // never let callers pick paths
        if ($this->stateDir !== null) {
            $options['cache_dir'] = $this->stateDir . '/seeder';
        }
        $crawler = $this->guard->protect(Config::build([$site], [], 1, 1)[0]);
        return Integrations::seed($site, $options, $crawler->options());
    }

    /** @param array<string, mixed> $options */
    public function ask(string $url, string $question, array $options = []): string
    {
        if (trim($question) === '') {
            throw new \InvalidArgumentException('q (question) is required.');
        }
        return Integrations::ask($this->okPage($url, $options), $question);
    }

    /** Applies the output ceiling to large text. */
    public function clip(string $text): string
    {
        $max = $this->limits->maxOutputChars;
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return mb_substr($text, 0, $max) . "\n\n[truncated: " . (mb_strlen($text) - $max) . ' more characters]';
    }

    /**
     * crawl4ai /screenshot: full-page PNG, base64.
     * @return array{screenshot: string, url: string}
     */
    public function screenshot(string $url, float $wait = 2.0, bool $waitForImages = false): array
    {
        $page = $this->rendered($url, static fn (Crawler $c): Crawler => $c->screenshot()
            ->renderOptions(static fn (\Pam\Crawl\Render\RenderOptions $o) => $o->with(['delayBeforeReturn' => max(0.0, min(30.0, $wait)), 'waitForImages' => $waitForImages])));
        $png = $page->screenshot ?? throw new CrawlFailed('The renderer returned no screenshot', $page->status);
        return ['screenshot' => self::base64($png, "\x89PNG"), 'url' => $page->finalUrl];
    }

    /**
     * crawl4ai /pdf: printed page, base64.
     * @return array{pdf: string, url: string}
     */
    public function pdf(string $url): array
    {
        $page = $this->rendered($url, static fn (Crawler $c): Crawler => $c->capturePdf());
        $pdf = $page->pdfBytes ?? throw new CrawlFailed('The renderer returned no PDF', $page->status);
        return ['pdf' => self::base64($pdf, '%PDF'), 'url' => $page->finalUrl];
    }

    /**
     * crawl4ai /execute_js: runs the snippets in order and returns the crawl result
     * with `js_execution_result`.
     * @param list<string> $scripts
     * @return array<string, mixed>
     */
    public function executeJs(string $url, array $scripts): array
    {
        if ($scripts === [] || count($scripts) > 50) {
            throw new \InvalidArgumentException('scripts must be a list of 1 to 50 JavaScript snippets.');
        }
        $page = $this->rendered($url, static fn (Crawler $c): Crawler => $c->js(...$scripts));
        return Result::fromPage($page) + ['js_execution_result' => ['success' => true, 'results' => $page->jsResults]];
    }

    /** Whether browser endpoints can run. */
    public function canRender(): bool
    {
        return $this->renderer !== null || Integrations::browser();
    }

    /** @param \Closure(Crawler): Crawler $configure */
    private function rendered(string $url, \Closure $configure): Page
    {
        if (!$this->canRender()) {
            throw new Unavailable(self::BROWSER_HINT);
        }
        $url = $this->guard->check($url);
        if ($this->renderer === null && $this->guard->restricts() && !class_exists(self::GUARDED_RENDERER)) {
            // an older browser plugin would check the first URL only and let the page reach the network
            throw new Unavailable('Browser endpoints need pushinbr/pam-crawl-browser 0.1.4 or newer, which keeps pages behind the URL guard: pam composer require pushinbr/pam-crawl-browser:^0.1.4');
        }
        $page = $configure($this->crawler([$url]))->browser($this->renderer)->get();
        if ($this->observer !== null) {
            ($this->observer)($page);
        }
        if (!$page->ok) {
            throw new CrawlFailed($page->error ?? 'Crawl failed', $page->status);
        }
        return $page;
    }

    /** Artifacts may arrive raw or already base64-encoded. */
    private static function base64(string $data, string $magic): string
    {
        return str_starts_with($data, $magic) ? base64_encode($data) : $data;
    }

    /** @param array<string, mixed> $options */
    private function okPage(string $url, array $options = []): Page
    {
        $page = $this->page($url, $options);
        if (!$page->ok) {
            throw new CrawlFailed($page->error ?? 'Crawl failed', $page->status);
        }
        return $page;
    }

    /** @return class-string */
    private function dtoClass(string $dto): string
    {
        $dto = ltrim($dto, '\\');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $dto) !== 1) {
            throw new \InvalidArgumentException('dto must be a fully-qualified class name.');
        }
        if ($this->dtoNamespaces !== []) {
            $ok = false;
            foreach ($this->dtoNamespaces as $prefix) {
                $ok = $ok || str_starts_with($dto, ltrim($prefix, '\\'));
            }
            if (!$ok) {
                throw new \InvalidArgumentException("dto {$dto} is not in an allowed namespace.");
            }
        }
        if (!class_exists($dto)) {
            throw new \InvalidArgumentException("dto class {$dto} was not found.");
        }
        $ref = new \ReflectionClass($dto);
        if ($ref->isInternal() || $ref->isAbstract()) {
            throw new \InvalidArgumentException("dto {$dto} is not an extraction class.");
        }
        foreach ($ref->getProperties() as $property) {
            if ($property->getAttributes(Source::class, \ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return $dto;
            }
        }
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            if ($param->getAttributes(Source::class, \ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return $dto;
            }
        }
        throw new \InvalidArgumentException("dto {$dto} has no extraction attributes.");
    }

    /** Builds a content filter from a CLI/API spec, with a query override. */
    public static function fitFilter(mixed $spec, ?string $query = null, ?float $threshold = null): ?Filter
    {
        if (is_string($spec) && ($query !== null || $threshold !== null)) {
            $spec = array_filter(['type' => $spec, 'query' => $query, 'threshold' => $threshold], static fn ($v): bool => $v !== null);
        }
        return Config::filter($spec);
    }
}
