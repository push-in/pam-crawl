<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Options;

/**
 * URL discovery without crawling (crawl4ai AsyncUrlSeeder): sitemaps and/or the
 * Common Crawl index, glob filtering, nonsense-URL filtering, optional live
 * check (HEAD) or `<head>` extraction, BM25 relevance against a query
 * (min-max normalized, URL-string fallback), threshold, sort and limit.
 *
 *   $urls = UrlSeeder::for('example.com')->sources('sitemap+cc')->pattern('*\/blog/*')
 *       ->extractHead()->query('pricing')->scoreThreshold(0.3)->limit(500)->urls();
 *
 * Immutable: every builder returns a copy. `stream()` is lazy (discovery order,
 * no BM25); `urls()` collects, scores and sorts. Heads, live checks and URL lists
 * are cached on disk (default ./.cache/seeder; heads 7 days, lists 24 h).
 */
final readonly class UrlSeeder
{
    /** hard cap on URLs pulled from one discovery source (bounds the de-dup set) */
    public const int MAX_DISCOVERED = 200_000;
    private const array SOURCES = ['sitemap', 'cc'];

    /** @param iterable<string|SeedUrl>|null $list */
    private function __construct(
        private ?string $domain,
        private ?iterable $list,
        private Options $options,
        private string $source = 'sitemap+cc',
        private string $pattern = '*',
        private bool $extractHead = false,
        private bool $liveCheck = false,
        private ?string $query = null,
        private ?float $scoreThreshold = null,
        private int $limit = 0,
        private int $concurrency = 10,
        private ?float $hitsPerSecond = 10.0,
        private float $timeout = 5.0,
        private bool $filterNonsense = true,
        private bool $force = false,
        private ?string $cacheDir = '',
        private float $cacheTtl = 7 * 86400.0,
        private float $listTtl = 86400.0,
    ) {
    }

    /** Discover URLs of a domain ("example.com", "https://docs.example.com"). */
    public static function for(string $domain, Options $options = new Options()): self
    {
        return new self(trim($domain), null, $options);
    }

    /**
     * Validate / score a list you already have (crawl4ai extract_head_for_urls).
     * SeedUrl items keep their `source` tag.
     * @param iterable<string|SeedUrl> $urls
     */
    public static function list(iterable $urls, Options $options = new Options()): self
    {
        return new self(null, $urls, $options, extractHead: true);
    }

    // ---- configuration -----------------------------------------------------

    /** "sitemap", "cc" or "sitemap+cc". */
    public function sources(string $sources): self
    {
        foreach (self::parseSources($sources) as $s) {
            if (!in_array($s, self::SOURCES, true)) {
                throw new \InvalidArgumentException("Invalid source '$s'. Valid sources are: " . implode(', ', self::SOURCES));
            }
        }
        return $this->with(['source' => $sources]);
    }

    /** fnmatch glob over the URL, the URL without scheme, and without "www." ("*\/blog/*", "*.example.com/docs*"). */
    public function pattern(string $glob): self
    {
        return $this->with(['pattern' => $glob === '' ? '*' : $glob]);
    }

    /** Stream each page until `</head>` (64 KB max) and parse it. */
    public function extractHead(bool $extract = true): self
    {
        return $this->with(['extractHead' => $extract]);
    }

    /** HEAD each URL (one redirect followed); status becomes valid / not_valid. */
    public function liveCheck(bool $check = true): self
    {
        return $this->with(['liveCheck' => $check]);
    }

    /** BM25 over head text (needs extractHead) or URL-string relevance without heads. */
    public function query(?string $query): self
    {
        return $this->with(['query' => $query !== null && trim($query) !== '' ? $query : null]);
    }

    public function scoreThreshold(?float $threshold): self
    {
        return $this->with(['scoreThreshold' => $threshold]);
    }

    /** Max results (0 = unlimited). Applied while collecting, as in crawl4ai. */
    public function limit(int $max): self
    {
        return $this->with(['limit' => max(0, $max)]);
    }

    public function concurrency(int $concurrency): self
    {
        return $this->with(['concurrency' => max(1, $concurrency)]);
    }

    /** Global request rate for head/live checks (null = unpaced). */
    public function hitsPerSecond(?float $hits): self
    {
        return $this->with(['hitsPerSecond' => $hits !== null && $hits > 0 ? $hits : null]);
    }

    /** Per-request timeout (seconds) for head/live checks. */
    public function timeout(float $seconds): self
    {
        return $this->with(['timeout' => max(0.5, $seconds)]);
    }

    public function filterNonsense(bool $filter = true): self
    {
        return $this->with(['filterNonsense' => $filter]);
    }

    /** Bypass cached lists, heads and live checks (fresh results are still written). */
    public function force(bool $force = true): self
    {
        return $this->with(['force' => $force]);
    }

    /**
     * cache() => ./.cache/seeder, cache('/dir'), cache(false) disables.
     * $ttl: heads / live checks / CC lists (default 7 days); $listTtl: sitemap lists (default 24 h).
     */
    public function cache(string|bool $dir = true, ?float $ttl = null, ?float $listTtl = null): self
    {
        return $this->with([
            'cacheDir' => $dir === false ? null : ($dir === true ? '' : $dir),
            'cacheTtl' => $ttl ?? $this->cacheTtl,
            'listTtl' => $listTtl ?? $this->listTtl,
        ]);
    }

    // ---- terminals ---------------------------------------------------------

    /**
     * Collect, score, filter by threshold, sort by score and apply the limit.
     * @return list<SeedUrl>
     */
    public function urls(): array
    {
        $results = iterator_to_array($this->stream(), false);
        if ($this->query === null) {
            return $results;
        }
        $results = self::score($results, $this->query, $this->extractHead);
        if ($this->scoreThreshold !== null) {
            $results = array_values(array_filter($results, fn (SeedUrl $s): bool => ($s->score ?? 0.0) >= $this->scoreThreshold));
        }
        usort($results, static fn (SeedUrl $a, SeedUrl $b): int => ($b->score ?? 0.0) <=> ($a->score ?? 0.0));
        return $this->limit > 0 ? array_slice($results, 0, $this->limit) : $results;
    }

    /**
     * Lazily discovered + validated URLs (no BM25; use urls() for scoring).
     * @return \Generator<int, SeedUrl>
     */
    public function stream(): \Generator
    {
        $candidates = $this->candidates();
        if (!$this->extractHead && !$this->liveCheck) {
            $n = 0;
            foreach ($candidates as $url => $source) {
                yield new SeedUrl($url, SeedStatus::Unknown, source: $source);
                if ($this->limit > 0 && ++$n >= $this->limit) {
                    return;
                }
            }
            return;
        }
        yield from $this->validate($candidates);
    }

    /**
     * Seed several domains (crawl4ai many_urls).
     * @param list<string> $domains
     * @return array<string, list<SeedUrl>>
     */
    public function many(array $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            $out[$domain] = $this->with(['domain' => trim($domain), 'list' => null])->urls();
        }
        return $out;
    }

    /**
     * De-duplicated, pattern-matched URLs straight from the sources (url => source).
     * @return \Generator<string, string>
     */
    public function discover(): \Generator
    {
        $seen = [];
        if ($this->list !== null) {
            foreach ($this->list as $item) {
                [$url, $source] = $item instanceof SeedUrl ? [$item->url, $item->source] : [(string) $item, 'list'];
                if ($url === '' || isset($seen[$url]) || !self::matches($url, $this->pattern)) {
                    continue;
                }
                $seen[$url] = true;
                yield $url => $source;
            }
            return;
        }
        $sources = self::parseSources($this->source);
        foreach ($sources as $i => $source) {
            $urls = $source === 'cc' ? $this->fromCommonCrawl() : $this->fromSitemaps();
            try {
                foreach ($urls as $url) {
                    if (isset($seen[$url]) || !self::matches($url, $this->pattern)) {
                        continue;
                    }
                    if (count($seen) >= self::MAX_DISCOVERED * count($sources)) {
                        return;
                    }
                    $seen[$url] = true;
                    yield $url => $source;
                }
            } catch (\RuntimeException $e) {
                // an unavailable source (Common Crawl outages are common) only fails the
                // whole discovery when it is the last one and nothing was found at all
                if ($seen === [] && $i === count($sources) - 1) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Narrowest Common Crawl query for a domain + glob: the literal URL prefix of the
     * pattern when it pins a path on that host ("https://x.com/blog/*" => "x.com/blog/"),
     * otherwise the whole domain.
     */
    public static function ccScope(string $domain, string $pattern): string
    {
        $domain = rtrim((string) preg_replace('#^https?://#i', '', $domain), '/');
        $host = strtolower(explode('/', $domain, 2)[0]);
        $literal = (string) preg_replace('#^(https?|\*)://#i', '', $pattern);
        $literal = substr($literal, 0, strcspn($literal, '*?['));
        foreach ([$host . '/', 'www.' . $host . '/'] as $prefix) {
            if (strlen($literal) > strlen($prefix) && str_starts_with(strtolower($literal), $prefix)) {
                return $literal;
            }
        }
        return $domain;
    }

    // ---- crawl4ai helpers (public for reuse and tests) ---------------------

    /** crawl4ai `_match`: glob against the URL, the URL without scheme, and without "www.". */
    public static function matches(string $url, string $pattern): bool
    {
        if ($pattern === '*' || fnmatch($pattern, $url)) {
            return true;
        }
        $canon = str_contains($url, '://') ? explode('://', $url, 2)[1] : $url;
        return fnmatch($pattern, $canon) || (str_starts_with($canon, 'www.') && fnmatch($pattern, substr($canon, 4)));
    }

    /** crawl4ai `_is_nonsense_url`: utility files, admin/login/cart/search paths, print views, tiny paths. */
    public static function isNonsense(string $url): bool
    {
        $lower = strtolower($url);
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        if ($path === '') {
            $path = '/';
        }
        foreach (['/robots.txt', '/sitemap.xml', '/sitemap_index.xml'] as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }
        if (str_contains($path, '/sitemap') && (str_ends_with($path, '.xml') || str_ends_with($path, '.xml.gz') || str_ends_with($path, '.txt'))) {
            return true;
        }
        foreach (['ads.txt', 'humans.txt', 'security.txt', '.well-known/security.txt', 'crossdomain.xml', 'browserconfig.xml',
            'manifest.json', 'apple-app-site-association', '.well-known/apple-app-site-association', 'favicon.ico',
            'apple-touch-icon.png', 'android-chrome-192x192.png'] as $file) {
            if (str_ends_with($path, '/' . $file)) {
                return true;
            }
        }
        foreach (explode('/', $path) as $part) {
            if ($part !== '' && $part[0] === '.') {
                return true;
            }
        }
        foreach (['/wp-admin', '/wp-includes', '/wp-content/uploads', '/admin', '/login', '/signin', '/signup', '/register',
            '/checkout', '/cart', '/account', '/profile', '/search', '/404', '/error', '/.git', '/.svn', '/.hg', '/cgi-bin',
            '/scripts', '/includes'] as $segment) {
            if (str_contains($path, $segment)) {
                return true;
            }
        }
        foreach (['?print=', '&print=', '/print/', '_print.'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        return strlen(trim($path, '/')) < 3 && !in_array($path, ['/', '/en', '/de', '/fr', '/es', '/it'], true);
    }

    /**
     * crawl4ai `_apply_bm25_scoring`: valid entries with head text get min-max
     * normalized BM25; valid entries without head text (or without heads at all)
     * get the URL-string score; failed entries keep a null score.
     *
     * @param list<SeedUrl> $results
     * @return list<SeedUrl>
     */
    public static function score(array $results, string $query, bool $useHeads = true): array
    {
        $docs = [];
        $slots = [];
        foreach ($results as $i => $seed) {
            if ($useHeads && $seed->status !== SeedStatus::Valid) {
                continue;
            }
            $text = $useHeads && $seed->head !== null ? $seed->head->textContext() : '';
            if ($text !== '') {
                $docs[] = $text;
                $slots[] = $i;
            } else {
                $results[$i] = $seed->with(['score' => Relevance::url($query, $seed->url)]);
            }
        }
        foreach ($docs !== [] ? Relevance::bm25($query, $docs) : [] as $k => $score) {
            $results[$slots[$k]] = $results[$slots[$k]]->with(['score' => $score]);
        }
        return array_values($results);
    }

    // ---- internals ---------------------------------------------------------

    /**
     * @param array{domain?: ?string, list?: iterable<string|SeedUrl>|null, options?: Options, source?: string, pattern?: string,
     *     extractHead?: bool, liveCheck?: bool, query?: ?string, scoreThreshold?: ?float, limit?: int,
     *     concurrency?: int, hitsPerSecond?: ?float, timeout?: float, filterNonsense?: bool, force?: bool,
     *     cacheDir?: ?string, cacheTtl?: float, listTtl?: float} $changes
     */
    private function with(array $changes): self
    {
        return new self(
            domain: array_key_exists('domain', $changes) ? $changes['domain'] : $this->domain,
            list: array_key_exists('list', $changes) ? $changes['list'] : $this->list,
            options: $changes['options'] ?? $this->options,
            source: $changes['source'] ?? $this->source,
            pattern: $changes['pattern'] ?? $this->pattern,
            extractHead: $changes['extractHead'] ?? $this->extractHead,
            liveCheck: $changes['liveCheck'] ?? $this->liveCheck,
            query: array_key_exists('query', $changes) ? $changes['query'] : $this->query,
            scoreThreshold: array_key_exists('scoreThreshold', $changes) ? $changes['scoreThreshold'] : $this->scoreThreshold,
            limit: $changes['limit'] ?? $this->limit,
            concurrency: $changes['concurrency'] ?? $this->concurrency,
            hitsPerSecond: array_key_exists('hitsPerSecond', $changes) ? $changes['hitsPerSecond'] : $this->hitsPerSecond,
            timeout: $changes['timeout'] ?? $this->timeout,
            filterNonsense: $changes['filterNonsense'] ?? $this->filterNonsense,
            force: $changes['force'] ?? $this->force,
            cacheDir: array_key_exists('cacheDir', $changes) ? $changes['cacheDir'] : $this->cacheDir,
            cacheTtl: $changes['cacheTtl'] ?? $this->cacheTtl,
            listTtl: $changes['listTtl'] ?? $this->listTtl,
        );
    }

    /** @return list<string> */
    private static function parseSources(string $sources): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (string $s): string => strtolower(trim($s)),
            explode('+', $sources),
        ), static fn (string $s): bool => $s !== '')));
    }

    /** @return \Generator<string, string> url => source, nonsense removed */
    private function candidates(): \Generator
    {
        foreach ($this->discover() as $url => $source) {
            if ($this->filterNonsense && self::isNonsense($url)) {
                continue;
            }
            yield $url => $source;
        }
    }

    public function cacheStore(): SeedCache
    {
        return match ($this->cacheDir) {
            null => new SeedCache(null),
            '' => new SeedCache(SeedCache::default()->dir, $this->cacheTtl),
            default => new SeedCache($this->cacheDir, $this->cacheTtl),
        };
    }

    public function http(): HeadFetcher
    {
        return HeadFetcher::fromOptions($this->options, $this->concurrency, $this->hitsPerSecond, $this->timeout);
    }

    private function host(): string
    {
        $domain = (string) $this->domain;
        $withScheme = preg_match('#^https?://#i', $domain) ? $domain : 'https://' . $domain;
        $host = strtolower((string) parse_url($withScheme, PHP_URL_HOST));
        $port = parse_url($withScheme, PHP_URL_PORT);
        return $host . ($port !== null ? ':' . $port : '');
    }

    /** @return \Generator<int, string> */
    private function fromSitemaps(): \Generator
    {
        $host = $this->host();
        if ($host === '') {
            return;
        }
        $cache = $this->cacheStore();
        $cached = $this->force ? null : $cache->lines('sitemap', $host, $this->listTtl);
        if ($cached !== null) {
            yield from $cached;
            return;
        }
        $writer = $cache->writer('sitemap', $host);
        $complete = false;
        try {
            $count = 0;
            $options = $this->options->with(['timeout' => min($this->options->timeout, 15.0)]);
            foreach (['https', 'http'] as $scheme) {
                foreach (Sitemap::urls($scheme . '://' . $host . '/', $options, self::MAX_DISCOVERED) as $url) {
                    ++$count;
                    $writer->write($url);
                    yield $url;
                }
                if ($count > 0) {
                    break;
                }
            }
            $complete = $count > 0 && $count < self::MAX_DISCOVERED;
        } finally {
            if ($complete) {
                $writer->commit();
            } else {
                $writer->abort();
            }
        }
    }

    /** @return \Generator<int, string> */
    private function fromCommonCrawl(): \Generator
    {
        $cc = new CommonCrawl($this->http(), $this->cacheStore());
        yield from $cc->urls(self::ccScope((string) $this->domain, $this->pattern), $this->force, self::MAX_DISCOVERED);
    }

    /**
     * Head extraction / live check in bounded batches, cache first.
     * @param \Generator<string, string> $candidates
     * @return \Generator<int, SeedUrl>
     */
    private function validate(\Generator $candidates): \Generator
    {
        $kind = $this->extractHead ? 'head' : 'live';
        $cache = $this->cacheStore();
        $http = $this->http();
        $batch = max(64, $this->concurrency * 8);
        $emitted = 0;
        $limit = $this->limit > 0 ? $this->limit : PHP_INT_MAX;
        while ($candidates->valid()) {
            $hits = [];
            $misses = [];
            $room = $limit - $emitted;
            while ($candidates->valid() && count($misses) < min($batch, $room) && count($hits) < $batch) {
                $url = (string) $candidates->key();
                $source = $candidates->current();
                $candidates->next();
                $data = $this->force ? null : $cache->get($kind, $url);
                if ($data !== null) {
                    $hits[] = SeedUrl::fromArray($data)->with(['source' => $source]);
                } else {
                    $misses[$url] = $source;
                }
            }
            foreach ($hits as $hit) {
                yield $hit;
                if (++$emitted >= $limit) {
                    return;
                }
            }
            foreach ($this->check($http, $misses) as $seed) {
                $cache->put($kind, $seed->originalUrl ?? $seed->url, $seed->with(['source' => ''])->toArray());
                yield $seed;
                if (++$emitted >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * @param array<string, string> $urls url => source
     * @return \Generator<int, SeedUrl>
     */
    private function check(HeadFetcher $http, array $urls): \Generator
    {
        if ($urls === []) {
            return;
        }
        $probes = [];
        foreach ($urls as $url => $source) {
            $probes[] = $this->extractHead ? Probe::head((string) $url, $source) : Probe::check((string) $url, true, $source)->with(['maxRedirects' => 1]);
        }
        $retry = [];
        foreach ($http->run($probes) as $r) {
            // servers that refuse HEAD get one GET head peek instead
            if ($r->probe->method === 'HEAD' && in_array($r->status, [405, 501], true)) {
                $retry[] = Probe::head($r->probe->url, $r->probe->tag)->with(['maxRedirects' => 1, 'maxBytes' => 4096]);
                continue;
            }
            yield $this->toSeed($r);
        }
        foreach ($retry !== [] ? $http->run($retry) : [] as $r) {
            yield $this->toSeed($r);
        }
    }

    private function toSeed(Probed $r): SeedUrl
    {
        $source = Data::str($r->probe->tag);
        $original = $r->probe->url;
        if (!$this->extractHead) {
            $ok = $r->error === null && $r->status >= 200 && $r->status < 300;
            return new SeedUrl($original, $ok ? SeedStatus::Valid : SeedStatus::NotValid, source: $source,
                error: $ok ? null : ($r->error ?? 'HTTP ' . $r->status));
        }
        if (!$r->ok()) {
            return new SeedUrl($r->url, SeedStatus::NotValid, null, null, $source, $r->url !== $original ? $original : null,
                $r->error ?? 'HTTP ' . $r->status);
        }
        $type = strtolower($r->header('content-type') ?? '');
        $head = $type === '' || str_contains($type, 'html') ? Head::parse($r->body) : new Head();
        return new SeedUrl($r->url, SeedStatus::Valid, $head, null, $source, $r->url !== $original ? $original : null);
    }
}
