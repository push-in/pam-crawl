<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;
use Pam\Crawl\Page;

/**
 * Whole-domain URL discovery without deep crawling (crawl4ai DomainMapper).
 *
 * Sources (join with "+"):
 *   sitemap   per-host robots.txt Sitemap: lines, /sitemap.xml, /sitemap_index.xml
 *   cc        Common Crawl index (hosts and URLs)
 *   wayback   Wayback Machine CDX (hosts and URLs, 10 000 max)
 *   crt       certificate transparency (crt.sh) sub-domains, plus DNS guesses of common labels
 *   probe     common paths (DEFAULT_PROBE_PATHS) with soft-404 filtering
 *   robots    robots.txt Allow/Disallow paths, probed like `probe`
 *   feed      first RSS/Atom feed found at FEED_PATHS
 *   homepage  links on each host's homepage (+ alternate/next/prev/preload head links)
 *
 *   $urls = DomainMapper::for('example.com')->sources('sitemap+probe+feed')->query('pricing')->scan();
 *
 * Every request has a timeout; host-facing requests share one hits-per-second
 * budget and a per-host connection cap; each source has a wall-clock budget.
 * Results are SeedUrl objects whose `source` lists every source that found them.
 */
final readonly class DomainMapper
{
    public const array DEFAULT_PROBE_PATHS = ['/', '/docs', '/api', '/login', '/dashboard', '/blog', '/features', '/pricing',
        '/about', '/contact', '/auth/login', '/openapi.json', '/swagger.json', '/api-docs', '/graphql', '/status', '/health',
        '/changelog', '/terms', '/privacy', '/faq', '/help', '/support', '/products', '/services'];
    public const array DEFAULT_COMMON_SUBDOMAINS = ['www', 'app', 'api', 'docs', 'blog', 'admin', 'staging', 'dev', 'cloud',
        'mail', 'cdn', 'static', 'portal', 'dashboard', 'help', 'support', 'shop', 'store'];
    public const array FEED_PATHS = ['/feed', '/rss', '/atom.xml', '/feed.xml', '/rss.xml', '/index.xml', '/feed/rss', '/blog/feed', '/feed/atom'];
    public const array SOURCES = ['sitemap', 'cc', 'wayback', 'crt', 'probe', 'robots', 'feed', 'homepage'];
    public const string WAYBACK_CDX_URL = 'https://web.archive.org/cdx/search/cdx';
    public const string CRT_SH_URL = 'https://crt.sh/';

    private const array NONSENSE_SUFFIXES = ['/robots.txt', '/sitemap.xml', '/sitemap_index.xml', '/favicon.ico',
        '/apple-touch-icon.png', '/browserconfig.xml', '/manifest.json', '/ads.txt', '/humans.txt', '/crossdomain.xml'];
    private const array ASSET_EXTENSIONS = ['.js', '.css', '.scss', '.sass', '.less', '.map', '.woff', '.woff2', '.ttf', '.eot',
        '.otf', '.jpg', '.jpeg', '.png', '.gif', '.bmp', '.svg', '.webp', '.ico', '.avif', '.mp4', '.avi', '.mov', '.wmv', '.flv',
        '.webm', '.mp3', '.wav', '.ogg', '.m4a', '.flac', '.zip', '.tar', '.gz', '.rar', '.7z', '.bz2', '.pdf', '.doc', '.docx',
        '.xls', '.xlsx', '.ppt', '.pptx'];

    /**
     * @param list<string> $probePaths
     * @param list<string> $commonSubdomains
     */
    private function __construct(
        private string $domain,
        private Options $options,
        private string $source = 'sitemap+cc+crt+probe',
        private int $limit = 0,
        private int $concurrency = 50,
        private ?float $hitsPerSecond = 10.0,
        private bool $force = false,
        private bool $extractHead = true,
        private bool $filterNonsense = true,
        private bool $soft404 = true,
        private ?string $query = null,
        private ?float $scoreThreshold = null,
        private array $probePaths = [],
        private array $commonSubdomains = [],
        private bool $includeSubdomains = true,
        private float $sourceTimeout = 30.0,
        private float $dnsTimeout = 3.0,
        private float $httpTimeout = 10.0,
        private string|bool $cache = true,
        private float $cacheTtl = 86400.0,
        /** cap on URLs taken from one source on one host */
        private int $maxPerSource = 50_000,
    ) {
    }

    public static function for(string $domain, Options $options = new Options()): self
    {
        return new self(strtolower(trim((string) preg_replace('#^https?://#i', '', trim($domain)), '/')), $options);
    }

    // ---- configuration -----------------------------------------------------

    public function sources(string $sources): self
    {
        foreach (self::parseSources($sources) as $s) {
            if (!in_array($s, self::SOURCES, true)) {
                throw new \InvalidArgumentException("Invalid source '$s'. Valid: " . implode(', ', self::SOURCES));
            }
        }
        return $this->with(['source' => $sources]);
    }

    public function limit(int $max): self
    {
        return $this->with(['limit' => max(0, $max)]);
    }

    public function concurrency(int $concurrency): self
    {
        return $this->with(['concurrency' => max(1, $concurrency)]);
    }

    public function hitsPerSecond(?float $hits): self
    {
        return $this->with(['hitsPerSecond' => $hits !== null && $hits > 0 ? $hits : null]);
    }

    public function force(bool $force = true): self
    {
        return $this->with(['force' => $force]);
    }

    public function extractHead(bool $extract = true): self
    {
        return $this->with(['extractHead' => $extract]);
    }

    public function filterNonsense(bool $filter = true): self
    {
        return $this->with(['filterNonsense' => $filter]);
    }

    public function soft404(bool $detect = true): self
    {
        return $this->with(['soft404' => $detect]);
    }

    public function query(?string $query): self
    {
        return $this->with(['query' => $query !== null && trim($query) !== '' ? $query : null]);
    }

    public function scoreThreshold(?float $threshold): self
    {
        return $this->with(['scoreThreshold' => $threshold]);
    }

    public function probePaths(string ...$paths): self
    {
        return $this->with(['probePaths' => [...$this->probePaths, ...array_values($paths)]]);
    }

    public function commonSubdomains(string ...$labels): self
    {
        return $this->with(['commonSubdomains' => [...$this->commonSubdomains, ...array_values($labels)]]);
    }

    public function includeSubdomains(bool $include = true): self
    {
        return $this->with(['includeSubdomains' => $include]);
    }

    /** Seconds: per discovery source, per DNS lookup, per HTTP request. */
    public function timeouts(?float $source = null, ?float $dns = null, ?float $http = null): self
    {
        return $this->with([
            'sourceTimeout' => $source ?? $this->sourceTimeout,
            'dnsTimeout' => $dns ?? $this->dnsTimeout,
            'httpTimeout' => $http ?? $this->httpTimeout,
        ]);
    }

    /** Scan-result cache (true = ./.cache/seeder, false = off) and its TTL in seconds (default 24 h). */
    public function cache(string|bool $dir = true, ?float $ttl = null): self
    {
        return $this->with(['cache' => $dir, 'cacheTtl' => $ttl ?? $this->cacheTtl]);
    }

    public function maxPerSource(int $max): self
    {
        return $this->with(['maxPerSource' => max(1, $max)]);
    }

    // ---- scan --------------------------------------------------------------

    /** @return list<SeedUrl> */
    public function scan(): array
    {
        $cache = $this->store();
        $key = $this->cacheKey();
        if (!$this->force && is_array($cached = $cache->get('mapper', $key, $this->cacheTtl)) && is_array($cached['results'] ?? null)) {
            $results = array_map(static fn (mixed $r): SeedUrl => SeedUrl::fromArray(Data::map($r)), array_values($cached['results']));
            return $this->limit > 0 ? array_slice($results, 0, $this->limit) : $results;
        }

        $sources = array_flip(self::parseSources($this->source));
        $http = $this->http();
        $found = new \ArrayObject(); // [url, source] pairs from host-independent sources
        $hosts = $this->discoverHosts($sources, $http, $found);
        if ($hosts === []) {
            return [];
        }
        $entries = [...$found->getArrayCopy(), ...$this->scanHosts($hosts, $sources, $http)];
        $results = self::dedup($entries, $this->domain);
        if ($this->filterNonsense) {
            $results = array_values(array_filter($results, static fn (SeedUrl $s): bool => !self::isNonsense($s->url)));
        }
        if ($this->extractHead) {
            $results = iterator_to_array(UrlSeeder::list($results, $this->options)->extractHead()->filterNonsense(false)
                ->concurrency($this->concurrency)->hitsPerSecond($this->hitsPerSecond)->timeout($this->httpTimeout)
                ->cache($this->cache)->force($this->force)->stream(), false);
        }
        if ($this->query !== null) {
            $results = UrlSeeder::score($results, $this->query, $this->extractHead);
            if ($this->scoreThreshold !== null) {
                $results = array_values(array_filter($results, fn (SeedUrl $s): bool => ($s->score ?? 0.0) >= $this->scoreThreshold));
            }
            usort($results, static fn (SeedUrl $a, SeedUrl $b): int => ($b->score ?? 0.0) <=> ($a->score ?? 0.0));
        }
        $cache->put('mapper', $key, ['version' => 1, 'domain' => $this->domain, 'created_at' => gmdate('c'),
            'results' => array_map(static fn (SeedUrl $s): array => $s->toArray(), $results)]);
        return $this->limit > 0 ? array_slice($results, 0, $this->limit) : $results;
    }

    // ---- host discovery ----------------------------------------------------

    /**
     * @param array<string, int> $sources
     * @param \ArrayObject<int, array{string, string}> $found
     * @return list<string>
     */
    private function discoverHosts(array $sources, HeadFetcher $http, \ArrayObject $found): array
    {
        $base = $this->domain;
        $hosts = [$base => true];
        if (isset($sources['wayback'])) {
            foreach ($this->wayback($this->includeSubdomains ? '*.' . $base . '/*' : $base . '/*') as $url) {
                $found[] = [$url, 'wayback'];
                $host = self::hostOf($url);
                if ($this->includeSubdomains && self::under($host, $base)) {
                    $hosts[$host] = true;
                }
            }
        }
        if ($this->includeSubdomains) {
            if (isset($sources['crt'])) {
                foreach ($this->crt($http) as $host) {
                    $hosts[$host] = true;
                }
            }
            if (isset($sources['cc'])) {
                foreach ($this->commonCrawl($http, $found) as $host) {
                    $hosts[$host] = true;
                }
            }
            if (isset($sources['crt']) || isset($sources['probe'])) {
                foreach ($this->guessSubdomains($http) as $host) {
                    $hosts[$host] = true;
                }
            }
        } elseif (isset($sources['cc'])) {
            $this->commonCrawl($http, $found);
        }
        return $this->validateHosts(array_keys($hosts), $http);
    }

    /** @return list<string> sub-domains from certificate transparency logs */
    private function crt(HeadFetcher $http): array
    {
        $reply = $http->one(Probe::get(self::CRT_SH_URL . '?q=' . rawurlencode('%.' . $this->domain) . '&output=json', 32 * 1024 * 1024, timeout: min(30.0, $this->sourceTimeout)));
        return $reply->status === 200 ? self::parseCrt($reply->body, $this->domain) : [];
    }

    /**
     * Host names under $base from a crt.sh JSON payload (tolerates a truncated body).
     * @return list<string>
     */
    public static function parseCrt(string $json, string $base): array
    {
        $hosts = [];
        if (preg_match_all('/"(?:common_name|name_value)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $json, $m)) {
            foreach ($m[1] as $value) {
                foreach (explode("\n", str_replace('\n', "\n", $value)) as $name) {
                    $name = strtolower(trim($name));
                    if (str_starts_with($name, '*.')) {
                        $name = substr($name, 2);
                    }
                    if ($name !== '' && self::under($name, $base)) {
                        $hosts[$name] = true;
                    }
                }
            }
        }
        return array_keys($hosts);
    }

    /** @return \Generator<int, string> archived URLs (CDX "original" field) */
    private function wayback(string $match): \Generator
    {
        $url = self::WAYBACK_CDX_URL . '?' . http_build_query(['url' => $match, 'output' => 'text', 'fl' => 'original',
            'collapse' => 'urlkey', 'limit' => (string) min(10_000, $this->maxPerSource)]);
        $deadline = microtime(true) + $this->sourceTimeout;
        try {
            foreach (LineStream::open($url, min(10.0, $this->sourceTimeout), $this->sourceTimeout, 15.0, $this->options->userAgent) as $line) {
                $line = trim($line);
                if (preg_match('#^https?://#i', $line)) {
                    yield $line;
                }
                if (microtime(true) > $deadline) {
                    return;
                }
            }
        } catch (\RuntimeException) {
            return;
        }
    }

    /**
     * @param \ArrayObject<int, array{string, string}> $found
     * @return list<string>
     */
    private function commonCrawl(HeadFetcher $http, \ArrayObject $found): array
    {
        $hosts = [];
        $deadline = microtime(true) + $this->sourceTimeout;
        try {
            $cc = new CommonCrawl($http, new SeedCache($this->store()->dir), $this->sourceTimeout);
            foreach ($cc->urls($this->domain, $this->force, $this->maxPerSource) as $url) {
                $host = self::hostOf($url);
                if (!self::under($host, $this->domain)) {
                    continue;
                }
                $hosts[$host] = true;
                if ($host === $this->domain || $this->includeSubdomains) {
                    $found[] = [$url, 'cc'];
                }
                if (microtime(true) > $deadline) {
                    break;
                }
            }
        } catch (\RuntimeException) {
        }
        return array_keys($hosts);
    }

    /** @return list<string> common labels that resolve (skipped for wildcard DNS zones) */
    private function guessSubdomains(HeadFetcher $http): array
    {
        $labels = array_values(array_unique([...self::DEFAULT_COMMON_SUBDOMAINS, ...$this->commonSubdomains]));
        $wildcard = 'pam-' . bin2hex(random_bytes(5));
        $probes = [Probe::connect('https://' . $wildcard . '.' . $this->domain . '/', $wildcard, $this->dnsTimeout)];
        foreach ($labels as $label) {
            $probes[] = Probe::connect('https://' . $label . '.' . $this->domain . '/', $label, $this->dnsTimeout);
        }
        $resolved = [];
        $dns = new HeadFetcher(count($probes), null, $this->dnsTimeout, $this->dnsTimeout, 0, $this->options->userAgent, $this->options->verifyTls,
            curlOptions: $this->options->curlOptions, urlGuard: $this->options->urlGuard);
        foreach ($dns->run($probes) as $r) {
            if ($r->resolved()) {
                $resolved[Data::str($r->probe->tag)] = true;
            }
        }
        if (isset($resolved[$wildcard])) {
            return [];
        }
        return array_map(fn (string $label): string => $label . '.' . $this->domain, array_keys($resolved));
    }

    /**
     * Hosts answering HTTP(S) at all (any status); https first, then http.
     * @param list<string> $hosts
     * @return list<string>
     */
    private function validateHosts(array $hosts, HeadFetcher $http): array
    {
        $ok = [];
        $retry = [];
        foreach ($http->run(array_map(static fn (string $h): Probe => Probe::check('https://' . $h . '/', false, $h), $hosts)) as $r) {
            if ($r->answered()) {
                $ok[Data::str($r->probe->tag)] = true;
            } else {
                $retry[] = Probe::check('http://' . Data::str($r->probe->tag) . '/', false, $r->probe->tag);
            }
        }
        foreach ($retry !== [] ? $http->run($retry) : [] as $r) {
            if ($r->answered()) {
                $ok[Data::str($r->probe->tag)] = true;
            }
        }
        return array_values(array_filter($hosts, static fn (string $h): bool => isset($ok[$h])));
    }

    // ---- per-host sources --------------------------------------------------

    /**
     * @param list<string> $hosts
     * @param array<string, int> $sources
     * @return list<array{string, string}> [url, source]
     */
    private function scanHosts(array $hosts, array $sources, HeadFetcher $http): array
    {
        $out = [];
        $fingerprints = $this->soft404 ? $this->fingerprints($hosts, $http) : [];
        $robots = isset($sources['robots']) || isset($sources['sitemap']) ? $this->robots($hosts, $http) : [];

        if (isset($sources['sitemap'])) {
            foreach ($hosts as $host) {
                $urls = $this->sitemapUrls($host, $robots[$host]['sitemaps'] ?? []);
                if (isset($fingerprints[$host]) && count($urls) > 5 && $this->allSoft404($urls, $fingerprints[$host], $http)) {
                    continue; // every sample is the soft-404 page: the sitemap lies
                }
                foreach ($urls as $url) {
                    $out[] = [$url, 'sitemap'];
                }
            }
        }
        if (isset($sources['probe']) || isset($sources['robots'])) {
            $paths = [];
            foreach ($hosts as $host) {
                $list = [...self::DEFAULT_PROBE_PATHS, ...$this->probePaths];
                if (isset($sources['robots'])) {
                    $list = [...$list, ...($robots[$host]['paths'] ?? [])];
                }
                $paths[$host] = array_values(array_unique($list));
            }
            foreach ($this->probe($paths, $fingerprints, $http) as $url) {
                $out[] = [$url, 'probe'];
            }
        }
        if (isset($sources['feed'])) {
            foreach ($this->feeds($hosts, $http) as $url) {
                $out[] = [$url, 'feed'];
            }
        }
        if (isset($sources['homepage'])) {
            foreach ($this->homepages($hosts, $http) as $url) {
                $out[] = [$url, 'homepage'];
            }
        }
        return $out;
    }

    /**
     * @param list<string> $hosts
     * @return array<string, Soft404> only hosts that answer 200 for nonsense paths
     */
    private function fingerprints(array $hosts, HeadFetcher $http): array
    {
        $probes = array_map(static fn (string $h): Probe => Probe::get('https://' . $h . '/pam-probe-' . bin2hex(random_bytes(6)), Soft404::SAMPLE_BYTES, $h), $hosts);
        $out = [];
        foreach ($http->run($probes) as $r) {
            if ($r->error === null) {
                $fp = Soft404::fromResponse($r->status, $r->body, $r->header('content-length'));
                if ($fp->relevant()) {
                    $out[Data::str($r->probe->tag)] = $fp;
                }
            }
        }
        return $out;
    }

    /**
     * @param list<string> $hosts
     * @return array<string, array{sitemaps: list<string>, paths: list<string>}>
     */
    private function robots(array $hosts, HeadFetcher $http): array
    {
        $out = [];
        $retry = [];
        foreach ($http->run(array_map(static fn (string $h): Probe => Probe::get('https://' . $h . '/robots.txt', 512 * 1024, $h), $hosts)) as $r) {
            if ($r->status === 200 && $r->error === null) {
                $out[Data::str($r->probe->tag)] = self::parseRobots($r->body);
            } else {
                $retry[] = Probe::get('http://' . Data::str($r->probe->tag) . '/robots.txt', 512 * 1024, $r->probe->tag);
            }
        }
        foreach ($retry !== [] ? $http->run($retry) : [] as $r) {
            if ($r->status === 200 && $r->error === null) {
                $out[Data::str($r->probe->tag)] = self::parseRobots($r->body);
            }
        }
        return $out;
    }

    /**
     * crawl4ai `_scan_robots_txt`: Sitemap: URLs, and Allow/Disallow paths without
     * wildcards (longer than "/") as probe candidates.
     * @return array{sitemaps: list<string>, paths: list<string>}
     */
    public static function parseRobots(string $body): array
    {
        $sitemaps = [];
        $paths = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim($line);
            $lower = strtolower($line);
            $value = trim(explode(':', $line, 2)[1] ?? '');
            if (str_starts_with($lower, 'sitemap:')) {
                if ($value !== '') {
                    $sitemaps[] = $value;
                }
            } elseif (str_starts_with($lower, 'disallow:') || str_starts_with($lower, 'allow:')) {
                if ($value !== '' && !str_contains($value, '*') && strlen($value) > 1) {
                    $paths[] = $value;
                }
            }
        }
        return ['sitemaps' => $sitemaps, 'paths' => array_values(array_unique($paths))];
    }

    /**
     * @param list<string> $declared
     * @return list<string>
     */
    private function sitemapUrls(string $host, array $declared): array
    {
        $roots = $declared !== [] ? $declared : ['https://' . $host . '/sitemap.xml', 'https://' . $host . '/sitemap_index.xml'];
        $options = $this->options->with(['timeout' => $this->httpTimeout, 'connectTimeout' => min($this->options->connectTimeout, $this->httpTimeout),
            'delay' => $this->hitsPerSecond !== null ? 1.0 / $this->hitsPerSecond : 0.0]);
        $deadline = microtime(true) + $this->sourceTimeout;
        $urls = [];
        foreach (Sitemap::walk($roots, $options, $this->maxPerSource) as $entry) {
            $urls[] = $entry['loc'];
            if (microtime(true) > $deadline) {
                break;
            }
        }
        return $urls;
    }

    /** @param list<string> $urls */
    private function allSoft404(array $urls, Soft404 $fp, HeadFetcher $http): bool
    {
        $sample = array_map(static fn (int $k): string => $urls[$k], (array) array_rand($urls, min(5, count($urls))));
        $soft = 0;
        foreach ($http->run(array_map(static fn (string $u): Probe => Probe::get($u, Soft404::SAMPLE_BYTES), $sample)) as $r) {
            if ($r->error === null && $fp->matches($r->status, $r->body)) {
                ++$soft;
            }
        }
        return $soft === count($sample);
    }

    /**
     * HEAD every path (GET when HEAD is refused); drop >= 400 and soft-404 pages.
     * @param array<string, list<string>> $paths host => paths
     * @param array<string, Soft404> $fingerprints
     * @return list<string>
     */
    private function probe(array $paths, array $fingerprints, HeadFetcher $http): array
    {
        $probes = (static function () use ($paths): \Generator {
            foreach ($paths as $host => $list) {
                foreach ($list as $path) {
                    $path = '/' . ltrim($path, '/');
                    yield Probe::check('https://' . $host . $path, true, $host);
                }
            }
        })();
        $deadline = microtime(true) + $this->sourceTimeout;
        $verify = [];
        $found = [];
        foreach ($http->run($probes) as $r) {
            $host = Data::str($r->probe->tag);
            if (in_array($r->status, [405, 501], true)) {
                $verify[] = Probe::get($r->probe->url, Soft404::SAMPLE_BYTES, $host);
            } elseif ($r->error === null && $r->status > 0 && $r->status < 400) {
                if (isset($fingerprints[$host]) && $r->status === 200) {
                    $verify[] = Probe::get($r->probe->url, Soft404::SAMPLE_BYTES, $host);
                } else {
                    $found[] = $r->url;
                }
            }
            if (microtime(true) > $deadline) {
                break;
            }
        }
        foreach ($verify !== [] ? $http->run($verify) : [] as $r) {
            $fp = $fingerprints[Data::str($r->probe->tag)] ?? null;
            if ($r->error === null && $r->status > 0 && $r->status < 400 && !($fp?->matches($r->status, $r->body) ?? false)) {
                $found[] = $r->url;
            }
        }
        return $found;
    }

    /**
     * First working feed per host, in FEED_PATHS order.
     * @param list<string> $hosts
     * @return list<string>
     */
    private function feeds(array $hosts, HeadFetcher $http): array
    {
        $probes = [];
        foreach ($hosts as $host) {
            foreach (self::FEED_PATHS as $i => $path) {
                $probes[] = Probe::get('https://' . $host . $path, 5 * 1024 * 1024, [$host, $i]);
            }
        }
        $best = [];
        foreach ($http->run($probes) as $r) {
            $tag = Data::items($r->probe->tag);
            $host = Data::str($tag[0] ?? '');
            $rank = Data::int($tag[1] ?? 0);
            if ($r->status !== 200 || $r->error !== null || $r->truncated) {
                continue;
            }
            $type = strtolower($r->header('content-type') ?? '');
            $head = substr($r->body, 0, 500);
            if (!str_contains($type, 'xml') && !str_contains($type, 'rss') && !str_contains($type, 'atom')
                && !str_starts_with(ltrim($r->body), '<?xml') && !str_contains($head, '<rss') && !str_contains($head, '<feed')) {
                continue;
            }
            $urls = self::parseFeed($r->body, $r->url);
            if ($urls !== [] && (!isset($best[$host]) || $rank < $best[$host][0])) {
                $best[$host] = [$rank, $urls];
            }
        }
        return array_merge(...array_values(array_map(static fn (array $b): array => $b[1], $best)));
    }

    /**
     * Entry URLs of an RSS or Atom document (item/link, entry/link@href, permalink guid fallback).
     * @return list<string>
     */
    public static function parseFeed(string $xml, string $baseUrl): array
    {
        try {
            $doc = \Dom\XMLDocument::createFromString($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_RECOVER);
        } catch (\Throwable) {
            return [];
        }
        $xpath = new \Dom\XPath($doc);
        $urls = [];
        foreach ($xpath->query("//*[local-name()='item']/*[local-name()='link']") as $link) {
            $text = trim($link->textContent ?? '');
            if ($text !== '') {
                $urls[] = Url::resolve($baseUrl, $text);
            }
        }
        foreach ($xpath->query("//*[local-name()='entry']/*[local-name()='link']") as $link) {
            $href = $link instanceof \Dom\Element ? trim((string) $link->getAttribute('href')) : '';
            if ($href !== '') {
                $urls[] = Url::resolve($baseUrl, $href);
            }
        }
        if ($urls === []) {
            foreach ($xpath->query("//*[local-name()='item']/*[local-name()='guid']") as $guid) {
                $permalink = $guid instanceof \Dom\Element ? strtolower((string) ($guid->getAttribute('isPermaLink') ?? 'true')) : 'true';
                $text = trim($guid->textContent ?? '');
                if ($permalink === 'true' && str_starts_with($text, 'http')) {
                    $urls[] = $text;
                }
            }
        }
        return $urls;
    }

    /**
     * @param list<string> $hosts
     * @return list<string>
     */
    private function homepages(array $hosts, HeadFetcher $http): array
    {
        $urls = [];
        foreach ($http->run(array_map(static fn (string $h): Probe => Probe::get('https://' . $h . '/', 5 * 1024 * 1024, $h), $hosts)) as $r) {
            if ($r->status !== 200 || $r->error !== null) {
                continue;
            }
            $page = new Page(new Response(new Request($r->probe->url), $r->url, 200, $r->headers + ['content-type' => ['text/html']], $r->body, $r->elapsed), $this->options);
            foreach ($page->links->internal as $link) {
                if (self::under(self::hostOf($link->url), $this->domain)) {
                    $urls[] = $link->url;
                }
            }
            $head = Head::parse((string) strstr($r->body, '</head>', true) ?: substr($r->body, 0, Probe::HEAD_BYTES));
            foreach (['alternate', 'preload', 'prefetch', 'next', 'prev'] as $rel) {
                foreach ($head->links[$rel] ?? [] as $entry) {
                    $href = $entry['href'] ?? '';
                    if ($href === '') {
                        continue;
                    }
                    $full = Url::resolve($page->baseUrl, $href);
                    if (self::under(self::hostOf($full), $this->domain)) {
                        $urls[] = $full;
                    }
                }
            }
            $page->free();
        }
        return $urls;
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * Normalize, de-duplicate (trailing slash / case-insensitive) and merge source tags.
     * @param list<array{string, string}> $entries
     * @return list<SeedUrl>
     */
    public static function dedup(array $entries, string $base): array
    {
        $seen = [];
        foreach ($entries as [$url, $source]) {
            $absolute = preg_match('#^https?://#i', $url) ? $url : Url::resolve('https://' . $base . '/', $url);
            $normalized = Url::normalize($absolute);
            if ($normalized === '') {
                continue;
            }
            $key = strtolower(rtrim($normalized, '/'));
            if (isset($seen[$key])) {
                $seen[$key][1][$source] = true;
            } else {
                $seen[$key] = [$normalized, [$source => true]];
            }
        }
        $out = [];
        foreach ($seen as [$url, $tags]) {
            $tags = array_keys($tags);
            sort($tags);
            $out[] = new SeedUrl($url, SeedStatus::Valid, source: implode('+', $tags));
        }
        return $out;
    }

    /** crawl4ai DomainMapper `_is_nonsense`: utility files, dot-paths, assets, build chunks, escaped junk. */
    public static function isNonsense(string $url): bool
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        foreach (self::NONSENSE_SUFFIXES as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }
        foreach (['/.well-known/', '/.git/', '/.svn/', '/.hg/', '/_next/', '/webpack'] as $needle) {
            if (str_contains($path, $needle)) {
                return true;
            }
        }
        if (str_contains($path, '/sitemap') && (str_ends_with($path, '.xml') || str_ends_with($path, '.xml.gz') || str_ends_with($path, '.txt'))) {
            return true;
        }
        foreach (self::ASSET_EXTENSIONS as $ext) {
            if (str_ends_with($path, $ext)) {
                return true;
            }
        }
        foreach (explode('/', $path) as $part) {
            if ($part !== '' && $part[0] === '.' && $part !== '.' && $part !== '..') {
                return true;
            }
        }
        foreach (['%5C', '%0A', '%0D', '\\n', '\\r'] as $junk) {
            if (str_contains($url, $junk)) {
                return true;
            }
        }
        return false;
    }

    private static function under(string $host, string $base): bool
    {
        return $host !== '' && ($host === $base || str_ends_with($host, '.' . $base));
    }

    private static function hostOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /** @return list<string> */
    private static function parseSources(string $sources): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), explode('+', $sources)))));
    }

    private function http(): HeadFetcher
    {
        return new HeadFetcher($this->concurrency, $this->hitsPerSecond, $this->httpTimeout, min($this->options->connectTimeout, $this->httpTimeout),
            $this->options->perHost, $this->options->userAgent, $this->options->verifyTls, $this->options->proxies,
            $this->options->curlOptions, $this->options->urlGuard);
    }

    private function store(): SeedCache
    {
        return match (true) {
            $this->cache === false => new SeedCache(null),
            $this->cache === true => new SeedCache(SeedCache::default()->dir, $this->cacheTtl),
            default => new SeedCache((string) $this->cache, $this->cacheTtl),
        };
    }

    private function cacheKey(): string
    {
        $sources = self::parseSources($this->source);
        sort($sources);
        return json_encode([$this->domain, $sources, $this->filterNonsense, $this->soft404, $this->includeSubdomains, $this->extractHead,
            $this->query, $this->scoreThreshold, $this->probePaths, $this->commonSubdomains, $this->maxPerSource]) ?: $this->domain;
    }

    /**
     * @param array{domain?: string, options?: Options, source?: string, limit?: int, concurrency?: int,
     *     hitsPerSecond?: ?float, force?: bool, extractHead?: bool, filterNonsense?: bool, soft404?: bool,
     *     query?: ?string, scoreThreshold?: ?float, probePaths?: list<string>, commonSubdomains?: list<string>,
     *     includeSubdomains?: bool, sourceTimeout?: float, dnsTimeout?: float, httpTimeout?: float,
     *     cache?: string|bool, cacheTtl?: float, maxPerSource?: int} $changes
     */
    private function with(array $changes): self
    {
        return new self(
            domain: $changes['domain'] ?? $this->domain,
            options: $changes['options'] ?? $this->options,
            source: $changes['source'] ?? $this->source,
            limit: $changes['limit'] ?? $this->limit,
            concurrency: $changes['concurrency'] ?? $this->concurrency,
            hitsPerSecond: array_key_exists('hitsPerSecond', $changes) ? $changes['hitsPerSecond'] : $this->hitsPerSecond,
            force: $changes['force'] ?? $this->force,
            extractHead: $changes['extractHead'] ?? $this->extractHead,
            filterNonsense: $changes['filterNonsense'] ?? $this->filterNonsense,
            soft404: $changes['soft404'] ?? $this->soft404,
            query: array_key_exists('query', $changes) ? $changes['query'] : $this->query,
            scoreThreshold: array_key_exists('scoreThreshold', $changes) ? $changes['scoreThreshold'] : $this->scoreThreshold,
            probePaths: $changes['probePaths'] ?? $this->probePaths,
            commonSubdomains: $changes['commonSubdomains'] ?? $this->commonSubdomains,
            includeSubdomains: $changes['includeSubdomains'] ?? $this->includeSubdomains,
            sourceTimeout: $changes['sourceTimeout'] ?? $this->sourceTimeout,
            dnsTimeout: $changes['dnsTimeout'] ?? $this->dnsTimeout,
            httpTimeout: $changes['httpTimeout'] ?? $this->httpTimeout,
            cache: $changes['cache'] ?? $this->cache,
            cacheTtl: $changes['cacheTtl'] ?? $this->cacheTtl,
            maxPerSource: $changes['maxPerSource'] ?? $this->maxPerSource,
        );
    }
}
