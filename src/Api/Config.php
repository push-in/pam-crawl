<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Content\Bm25Filter;
use Pam\Crawl\Content\Filter as ContentFilter;
use Pam\Crawl\Content\MainContentFilter;
use Pam\Crawl\Content\PruningFilter;
use Pam\Crawl\Crawl;
use Pam\Crawl\Crawler;
use Pam\Crawl\Frontier\Score;
use Pam\Crawl\Frontier\Scope;
use Pam\Crawl\Frontier\Strategy;

/**
 * Maps loose option arrays onto the fluent Crawler. Accepts our own keys
 * (camelCase or snake_case), crawl4ai CrawlerRunConfig/BrowserConfig keys and
 * crawl4ai's serialized {"type": ..., "params": {...}} form. Browser-only
 * crawl4ai settings are accepted and reported as ignored.
 */
final class Config
{
    /** Option reference, served at GET /schema and printed by `crawl options`. */
    public const array OPTIONS = [
        'concurrency' => ['int', 'Total parallel requests (crawl4ai semaphore_count)', 32],
        'per_host' => ['int', 'Parallel requests per host', 6],
        'delay' => ['float', 'Minimum seconds between requests to one host (mean_delay)', 0.0],
        'timeout' => ['float', 'Per-request timeout in seconds (page_timeout is ms)', 20.0],
        'retries' => ['int', 'Retries on network errors / 429 / 5xx', 2],
        'max_bytes' => ['int', 'Maximum body size per response', 10485760],
        'user_agent' => ['string', 'User-Agent header', null],
        'headers' => ['object', 'Extra request headers', []],
        'cookies' => ['object', 'Cookies (object or list of {name, value})', []],
        'proxy' => ['string|list', 'Proxy URL(s), rotated round-robin (proxy_config.server)', null],
        'insecure' => ['bool', 'Skip TLS verification (ignore_https_errors)', false],
        'robots' => ['bool', 'Respect robots.txt (check_robots_txt)', false],
        'cache_mode' => ['enum', 'enabled|disabled|bypass|read_only|write_only', 'bypass'],
        'selector' => ['string', 'CSS scope for everything (css_selector)', null],
        'target' => ['string|list', 'CSS selectors used for Markdown only (target_elements)', null],
        'exclude_tags' => ['list', 'Tags removed before Markdown (excluded_tags)', []],
        'exclude' => ['string', 'CSS selector removed before Markdown (excluded_selector)', null],
        'word_threshold' => ['int', 'Minimum words per text block (word_count_threshold)', 1],
        'exclude_external_links' => ['bool', 'Drop external links', false],
        'exclude_social_links' => ['bool', 'Drop social media links (exclude_social_media_links)', false],
        'exclude_domains' => ['list', 'Drop links to these domains', []],
        'exclude_external_images' => ['bool', 'Drop external images', false],
        'keep_forms' => ['bool', 'Keep <form> elements', false],
        'images' => ['bool', 'Include images in Markdown', true],
        'links' => ['bool', 'Include links in Markdown', true],
        'filter' => ['string|object', 'Content filter for fit markdown: pruning|bm25|main or {type, query, threshold}', 'main'],
        'strategy' => ['enum', 'Deep crawl: bfs|dfs|best-first (deep_crawl_strategy)', null],
        'depth' => ['int', 'Deep crawl max depth (max_depth)', 3],
        'max_pages' => ['int', 'Deep crawl page limit', 10],
        'only' => ['list', 'Follow only URLs matching these globs/regexes', []],
        'except' => ['list', 'Never follow URLs matching these globs/regexes', []],
        'keywords' => ['list', 'Best-first: score links by these keywords', []],
        'sitemap' => ['bool', 'Seed deep crawls from robots.txt/sitemap.xml', false],
        'subdomains' => ['bool', 'Deep crawl: follow subdomains', false],
        'external' => ['bool', 'Deep crawl: follow other hosts (include_external)', false],
        'ignore_query' => ['bool', 'Deep crawl: strip query strings when deduplicating', false],
        'random_user_agent' => ['bool', 'Rotate realistic browser User-Agents (user_agent_mode=random)', false],
        'jitter' => ['float', 'Random extra delay per request, seconds (max_range)', 0.0],
        'dedupe_content' => ['bool', 'Skip near-duplicate pages (simhash)', false],
        'retry_blocked' => ['int', 'Retry pages detected as anti-bot walls', 0],
        'session' => ['bool', 'Keep cookies across requests (session_id)', false],
    ];

    /** crawl4ai settings that only make sense with a browser: accepted and ignored. */
    private const array BROWSER_ONLY = ['browsertype', 'headless', 'viewport', 'viewportwidth', 'viewportheight', 'waituntil',
        'waitfor', 'waitfortimeout', 'waitforimages', 'jscode', 'jsonly', 'screenshot', 'screenshotwaitfor', 'pdf',
        'capturemhtml', 'scanfullpage', 'scrolldelay', 'magic', 'simulateuser', 'overridenavigator', 'removeoverlayelements',
        'processiframes', 'delaybeforereturnhtml', 'verbose', 'stream', 'textmode', 'lightmode',
        'usemanagedbrowser', 'usepersistentcontext', 'userdatadir', 'extraargs', 'ignorebodyvisibility',
        'adjustviewporttocontent', 'avoidads', 'avoidcss', 'maxrangetoscroll', 'imagedescriptionminwordthreshold',
        'imagescorethreshold', 'tablescorethreshold', 'logconsole', 'capturenetworkrequests', 'captureconsolemessages',
        'method', 'chromechannel', 'channel', 'javascriptenabled', 'acceptdownloads', 'downloadspath', 'storagestate',
        'debuggingport', 'host', 'cdpurl', 'browsermode', 'prefetch', 'shareddatadir', 'checkcache', 'semaphore',
        'markdowngenerator', 'extractionstrategy', 'chunkingstrategy', 'scrapingstrategy', 'proxyrotationstrategy',
        'experimental', 'tablescraping', 'tableextraction', 'url', 'urls', 'parserype', 'parsertype', 'onlytext',
        'keepdataattributes', 'keepattrs', 'preservehttpsforinternallinks', 'fetchssl', 'fetchsslcertificate',
        'excludeallimages', 'locale', 'timezoneid', 'geolocation', 'maxscrollsteps', 'virtualscrollconfig',
        'linkpreviewconfig', 'scoreLinks', 'scorelinks', 'excludeinternallinks', 'hooks', 'cachemodehints', 'deepcrawl'];

    /** Keys that select a deep crawl. */
    private const array DEEP_KEYS = ['deepcrawlstrategy', 'strategy', 'depth', 'maxdepth', 'maxpages', 'only', 'except',
        'includepatterns', 'excludepatterns', 'keywords', 'sitemap', 'subdomains', 'includesubdomains', 'external',
        'includeexternal', 'ignorequery', 'stripquery', 'deep'];

    /**
     * Unwraps crawl4ai's serialized config and flattens browser_config + crawler_config.
     * @param array<string, mixed> ...$layers later layers win
     * @return array<string, mixed>
     */
    public static function merge(array ...$layers): array
    {
        $out = [];
        foreach ($layers as $layer) {
            $layer = self::unwrap($layer);
            if (is_array($layer)) {
                foreach ($layer as $k => $v) {
                    $out[(string) $k] = $v;
                }
            }
        }
        return $out;
    }

    /** crawl4ai to_serializable_dict(): {"type": "X", "params": {...}} and {"type": "dict", "value": {...}}. */
    public static function unwrap(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value['type']) && is_string($value['type']) && array_key_exists('params', $value) && count($value) === 2) {
            $params = self::unwrap($value['params']);
            return is_array($params) ? ['__type' => $value['type']] + $params : $params;
        }
        if (($value['type'] ?? null) === 'dict' && array_key_exists('value', $value) && count($value) === 2) {
            return self::unwrap($value['value']);
        }
        return array_map(self::unwrap(...), $value);
    }

    /** @param array<string, mixed> $options */
    public static function isDeep(array $options): bool
    {
        foreach (array_keys($options) as $key) {
            if (in_array(self::norm((string) $key), self::DEEP_KEYS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Applies options; returns the configured crawler plus the keys that were ignored.
     * @param array<string, mixed> $options
     * @return array{Crawler, list<string>}
     */
    public static function apply(Crawler $c, array $options, int $maxPagesCap = PHP_INT_MAX, int $maxDepthCap = PHP_INT_MAX): array
    {
        $ignored = [];
        foreach ($options as $key => $v) {
            $key = (string) $key;
            if ($key === '__type' || $v === null) {
                continue;
            }
            $n = self::norm($key);
            $c = match ($n) {
                'concurrency', 'semaphorecount', 'maxconcurrency', 'maxsessionpermit' => $c->concurrency(Value::int($v, $key)),
                'perhost' => $c->perHost(Value::int($v, $key)),
                'delay', 'meandelay' => $c->delay(Value::float($v, $key)),
                'timeout' => $c->timeout(Value::float($v, $key)),
                'pagetimeout' => $c->timeout(Value::float($v, $key) / 1000),
                'retries', 'maxretries' => $c->retries(Value::int($v, $key)),
                'maxbytes' => $c->maxBytes(Value::int($v, $key)),
                'useragent' => $c->userAgent(Value::string($v, $key)),
                'headers' => $c->headers(Value::map($v, $key)),
                'cookies' => $c->cookies(Value::map($v, $key)),
                'proxy', 'proxies', 'proxyconfig' => $c->proxy(...self::proxies($v)),
                'insecure', 'ignorehttpserrors' => Value::bool($v) ? $c->insecure() : $c,
                'verifyssl', 'verifytls' => Value::bool($v) ? $c : $c->insecure(),
                'robots', 'checkrobotstxt', 'respectrobots' => $c->respectRobots(Value::bool($v)),
                'cachemode', 'cache' => self::cache($c, $v),
                'bypasscache' => Value::bool($v) ? $c->cacheMode(CacheMode::Bypass) : $c,
                'selector', 'cssselector' => $c->selector(Value::string($v, $key)),
                'target', 'targetelements' => $c->target(...Value::strings($v, $key)),
                'excludetags', 'excludedtags' => $c->excludeTags(...Value::strings($v, $key)),
                'exclude', 'excludedselector', 'excludeselector' => $c->exclude(Value::string($v, $key)),
                'wordthreshold', 'wordcountthreshold' => $c->wordThreshold(Value::int($v, $key)),
                'excludeexternallinks' => $c->excludeExternalLinks(Value::bool($v)),
                'excludesociallinks', 'excludesocialmedialinks' => $c->excludeSocialLinks(Value::bool($v)),
                'excludedomains', 'excludesocialmediadomains' => $c->excludeDomains(...Value::strings($v, $key)),
                'excludeexternalimages' => $c->excludeExternalImages(Value::bool($v)),
                'keepforms' => Value::bool($v) ? $c->keepForms() : $c,
                'removeforms' => Value::bool($v) ? $c : $c->keepForms(),
                'images', 'includeimages' => Value::bool($v) ? $c : $c->withoutImages(),
                'links', 'includelinks' => Value::bool($v) ? $c : $c->withoutLinks(),
                'filter', 'contentfilter' => ($f = self::filter($v)) === null ? $c : $c->filter($f),
                'depth', 'maxdepth' => $c->depth(min($maxDepthCap, Value::int($v, $key))),
                'maxpages', 'limit' => $c->limit(min($maxPagesCap, Value::int($v, $key))),
                'strategy' => $c->strategy(self::strategy($v)),
                'deepcrawlstrategy' => self::deep($c, $v, $maxPagesCap, $maxDepthCap, $ignored),
                'only', 'includepatterns' => $c->only(...Value::strings($v, $key)),
                'except', 'excludepatterns' => $c->except(...Value::strings($v, $key)),
                'keywords' => $c->prioritize(Score::keywords(...Value::strings($v, $key))),
                'sitemap' => $c->sitemap(Value::bool($v)),
                'subdomains', 'includesubdomains' => Value::bool($v) ? $c->includeSubdomains() : $c,
                'external', 'includeexternal', 'followexternal' => Value::bool($v) ? $c->followExternal() : $c,
                'ignorequery', 'stripquery' => Value::bool($v) ? $c->ignoreQueryStrings() : $c,
                'deep' => $c,
                'randomuseragent', 'rotateuseragent' => Value::bool($v) ? $c->randomUserAgent() : $c,
                'useragentmode' => strtolower(Value::text($v)) === 'random' ? $c->randomUserAgent() : $c,
                'jitter', 'maxrange' => $c->jitter(Value::float($v, $key)),
                'dedupe', 'dedupecontent' => Value::bool($v) ? $c->dedupeContent() : $c,
                'retryblocked' => is_bool($v) || !is_numeric($v) ? (Value::bool($v) ? $c->retryBlocked() : $c) : $c->retryBlocked(Value::int($v, $key)),
                'session', 'sessionid', 'cookiesession' => $v === false ? $c : $c->session(), // in-memory jar only: callers never pick files
                default => (function () use ($c, $key, &$ignored): Crawler {
                    $ignored[] = $key;
                    return $c;
                })(),
            };
        }
        return [$c, $ignored];
    }

    /**
     * @param list<string> $urls
     * @param array<string, mixed> $options
     * @return array{Crawler, list<string>} a crawler for the given seeds with options applied
     */
    public static function build(array $urls, array $options, int $maxPagesCap = PHP_INT_MAX, int $maxDepthCap = PHP_INT_MAX, int $defaultPages = 10): array
    {
        if (self::isDeep($options)) {
            $crawler = Crawl::site(...$urls)->respectRobots(false)->limit(min($defaultPages, $maxPagesCap))->depth(min(3, $maxDepthCap));
        } else {
            $crawler = Crawl::urls($urls);
        }
        return self::apply($crawler, $options, $maxPagesCap, $maxDepthCap);
    }

    public static function filter(mixed $spec): ?ContentFilter
    {
        if ($spec instanceof ContentFilter) {
            return $spec;
        }
        $params = [];
        if (is_array($spec)) {
            $spec = self::unwrap($spec);
            $params = is_array($spec) ? $spec : [];
            $type = Value::text($params['type'] ?? $params['__type'] ?? $params['name'] ?? 'pruning');
            // crawl4ai DefaultMarkdownGenerator {content_filter: {...}}
            if (isset($params['content_filter'])) {
                return self::filter($params['content_filter']);
            }
        } else {
            $type = Value::text($spec);
        }
        $type = strtolower(preg_replace('/(ContentFilter|Filter)$/i', '', $type) ?? $type);
        $threshold = isset($params['threshold']) ? Value::float($params['threshold'], 'threshold') : null;
        $query = $params['query'] ?? $params['user_query'] ?? $params['q'] ?? null;
        return match ($type) {
            '', 'none', 'raw', 'null' => null,
            'pruning', 'prune' => new PruningFilter(
                threshold: $threshold ?? 0.48,
                dynamic: ($params['threshold_type'] ?? 'fixed') === 'dynamic',
                minWords: isset($params['min_word_threshold']) ? Value::int($params['min_word_threshold']) : null,
            ),
            'bm25' => new Bm25Filter(
                query: is_string($query) && trim($query) !== '' ? $query : null,
                threshold: $threshold ?? (isset($params['bm25_threshold']) ? Value::float($params['bm25_threshold']) : 1.0),
            ),
            'main', 'fit', 'maincontent', 'readability' => new MainContentFilter(),
            default => throw new \InvalidArgumentException("Unknown content filter \"{$type}\" (use pruning, bm25 or main)."),
        };
    }

    public static function strategy(mixed $v): Strategy
    {
        $s = strtolower(str_replace(['_', ' '], '-', Value::text(is_array($v) ? ($v['__type'] ?? $v['type'] ?? '') : $v)));
        return match (true) {
            str_contains($s, 'dfs') || str_contains($s, 'depth') => Strategy::DepthFirst,
            str_contains($s, 'best') => Strategy::BestFirst,
            str_contains($s, 'bfs') || str_contains($s, 'breadth') || $s === '' => Strategy::BreadthFirst,
            default => throw new \InvalidArgumentException("Unknown strategy \"{$s}\" (use bfs, dfs or best-first)."),
        };
    }

    public static function cacheMode(mixed $v): CacheMode
    {
        if (is_bool($v)) {
            return $v ? CacheMode::Enabled : CacheMode::Bypass;
        }
        $s = strtolower(str_replace(['-', ' ', 'CacheMode.'], ['_', '_', ''], Value::text($v)));
        return match ($s) {
            'enabled', 'enable', 'on', '1', 'true', 'cache' => CacheMode::Enabled,
            'disabled', 'disable', 'off', '0', 'false', 'none' => CacheMode::Disabled,
            'bypass', 'fresh' => CacheMode::Bypass,
            'read_only', 'readonly' => CacheMode::ReadOnly,
            'write_only', 'writeonly' => CacheMode::WriteOnly,
            default => throw new \InvalidArgumentException('Unknown cache mode "' . Value::text($v) . '".'),
        };
    }

    /** @return array<string, array{type: string, description: string, default: mixed}> */
    public static function schema(): array
    {
        $out = [];
        foreach (self::OPTIONS as $name => [$type, $description, $default]) {
            $out[$name] = ['type' => $type, 'description' => $description, 'default' => $default];
        }
        return $out;
    }

    public static function norm(string $key): string
    {
        return strtolower(str_replace(['_', '-', ' '], '', $key));
    }

    private static function cache(Crawler $c, mixed $v): Crawler
    {
        $mode = self::cacheMode(is_string($v) && str_contains($v, '/') ? 'enabled' : $v);
        if ($mode === CacheMode::Disabled) {
            return $c->cacheMode(CacheMode::Disabled);
        }
        if (is_string($v) && str_contains($v, '/')) {
            return $c->cache($v);
        }
        // a cache file must already be configured (server CRAWL_CACHE / CLI --cache)
        return $c->options()->cachePath === null ? $c : $c->cacheMode($mode);
    }

    /** @param list<string> $ignored */
    private static function deep(Crawler $c, mixed $v, int $maxPagesCap, int $maxDepthCap, array &$ignored): Crawler
    {
        $v = self::unwrap($v);
        if (!is_array($v)) {
            return $c->strategy(self::strategy($v));
        }
        $c = $c->strategy(self::strategy($v));
        $params = $v;
        unset($params['__type'], $params['type']);
        // crawl4ai filter_chain / url_scorer objects are not portable; keep the common scalar ones
        $map = ['max_depth' => 'depth', 'max_pages' => 'max_pages', 'include_external' => 'external', 'score_threshold' => null];
        $flat = [];
        foreach ($params as $k => $val) {
            if (array_key_exists($k, $map)) {
                if ($map[$k] !== null) {
                    $flat[$map[$k]] = $val;
                }
            } elseif (in_array($k, ['filter_chain', 'url_scorer', 'logger'], true)) {
                $ignored[] = 'deep_crawl_strategy.' . $k;
            } else {
                $flat[$k] = $val;
            }
        }
        [$c, $more] = self::apply($c, $flat, $maxPagesCap, $maxDepthCap);
        array_push($ignored, ...array_map(static fn (string $k): string => 'deep_crawl_strategy.' . $k, $more));
        return $c;
    }

    /** @return list<string> */
    private static function proxies(mixed $v): array
    {
        if (is_array($v) && isset($v['server'])) {
            $server = Value::text($v['server']);
            if (isset($v['username']) && $v['username'] !== '') {
                $parts = parse_url(str_contains($server, '://') ? $server : 'http://' . $server) ?: [];
                $server = ($parts['scheme'] ?? 'http') . '://' . rawurlencode(Value::text($v['username'])) . ':'
                    . rawurlencode(Value::text($v['password'] ?? '')) . '@' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
            return [$server];
        }
        if (is_array($v) && array_is_list($v)) {
            $out = [];
            foreach ($v as $item) {
                array_push($out, ...self::proxies($item));
            }
            return $out;
        }
        return Value::strings($v, 'proxy');
    }

    /** Whether a key is a known browser-only crawl4ai setting (silently accepted). */
    public static function isBrowserOnly(string $key): bool
    {
        return in_array(self::norm($key), self::BROWSER_ONLY, true);
    }
}
