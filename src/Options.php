<?php

declare(strict_types=1);

namespace Pam\Crawl;

use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Content\Filter;
use Pam\Crawl\Render\RenderMode;
use Pam\Crawl\Render\RenderOptions;

/**
 * Immutable crawl configuration. Every builder method on Crawler returns a
 * modified copy, so a configured crawler can be reused and shared safely.
 */
final readonly class Options
{
    public const string DEFAULT_USER_AGENT =
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

    /**
     * @param array<string, string> $headers
     * @param list<string> $proxies
     * @param list<string> $excludeTags
     * @param list<string> $excludeDomains
     * @param list<string> $acceptTypes
     * @param array<string, string> $cookies
     * @param array<int, mixed> $curlOptions
     * @param list<string> $keepAttributes
     */
    public function __construct(
        // transport
        public int $concurrency = 32,
        public int $perHost = 6,
        public float $delay = 0.0,
        public float $timeout = 20.0,
        public float $connectTimeout = 10.0,
        public int $retries = 2,
        public int $maxBytes = 10 * 1024 * 1024,
        public int $maxRedirects = 10,
        public string $userAgent = self::DEFAULT_USER_AGENT,
        public array $headers = [],
        public array $cookies = [],
        public array $proxies = [],
        public bool $verifyTls = true,
        public bool $respectRobots = false,
        public array $acceptTypes = ['html', 'xhtml', 'xml', 'json', 'text/plain'],
        public string $method = 'GET',
        public ?string $body = null,
        public bool $allowFiles = false,
        public ?string $downloadsPath = null,
        public int $maxDownloadBytes = 512 * 1024 * 1024,
        public bool $certificate = false,
        /** @var list<string> rotate per request when non-empty */
        public array $userAgents = [],
        public float $jitter = 0.0,
        /** cookie jar file shared by all requests (login once, crawl authenticated); '' = in-memory session */
        public ?string $cookieJar = null,
        /** Extra curl options merged last (e.g. CURLOPT_PREREQFUNCTION for SSRF guards). */
        public array $curlOptions = [],
        // cache
        public ?string $cachePath = null,
        public CacheMode $cacheMode = CacheMode::Enabled,
        public float $cacheTtl = 86400.0,
        // content selection (crawl4ai: css_selector / target_elements / excluded_*)
        public ?string $selector = null,
        public ?string $target = null,
        public array $excludeTags = [],
        public ?string $excludeSelector = null,
        public int $wordThreshold = 1,
        public bool $excludeExternalLinks = false,
        public bool $excludeSocialLinks = false,
        public array $excludeDomains = [],
        public bool $excludeExternalImages = false,
        public bool $removeForms = true,
        public bool $excludeInternalLinks = false,
        public bool $excludeAllImages = false,
        public bool $onlyText = false,
        /** attributes kept in cleanedHtml (crawl4ai IMPORTANT_ATTRS + keep_attrs) */
        public array $keepAttributes = ['src', 'href', 'alt', 'title', 'width', 'height', 'class', 'id', 'rowspan', 'colspan'],
        public bool $keepDataAttributes = false,
        // markdown
        public bool $citations = false,
        public bool $includeImages = true,
        public bool $includeLinks = true,
        public ?Filter $filter = null,
        // rendering (only with a Renderer, e.g. pushinbr/pam-crawl-browser)
        public RenderMode $renderMode = RenderMode::Never,
        public RenderOptions $render = new RenderOptions(),
        // security (last, so positional callers of earlier releases keep working)
        /**
         * URL check (throws \InvalidArgumentException for a refused URL) that a renderer applies
         * to every request of a page, with $curlOptions (Api\UrlGuard::protect() sets both).
         *
         * @var (\Closure(string): mixed)|null
         */
        public ?\Closure $urlGuard = null,
    ) {
    }

    /** @param array<string, mixed> $changes constructor arguments by name */
    public function with(array $changes): self
    {
        return self::build(self::class, array_merge(get_object_vars($this), $changes));
    }

    /**
     * Named-argument construction from a merged array; still a strict-typed call
     * (wrong types and unknown names throw exactly like `new self(...$args)`).
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $args
     * @return T
     */
    private static function build(string $class, array $args): object
    {
        return new $class(...$args);
    }
}
