<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;
use Pam\Crawl\Seed\Head;

/**
 * crawl4ai SEOFilter: weighted head-quality score (title length, keywords in
 * title, meta description length, canonical, robots noindex, schema.org JSON-LD,
 * URL shape) must reach `threshold` (default 0.65).
 *
 * Cost: one head peek per new candidate (blocking, 3 s timeout) unless the URLs
 * were prefetched — see HeadCache. Unreachable URLs are rejected.
 * Differences from crawl4ai: the canonical comes from <link rel=canonical> (crawl4ai
 * reads a meta tag that never exists, so it always scored 0.5) and is compared
 * after normalization; "noindex" is matched case-insensitively.
 */
final class SeoFilter implements NetworkFilter
{
    public const array DEFAULT_WEIGHTS = [
        'title_length' => 0.15,
        'title_kw' => 0.18,
        'meta_description' => 0.12,
        'canonical' => 0.10,
        'robot_ok' => 0.20,
        'schema_org' => 0.10,
        'url_quality' => 0.15,
    ];

    private readonly ?string $keywordRegex;
    private HeadCache $heads;
    /** a HeadCache passed in (or bound to a crawl) is kept as is */
    private bool $ownHeads;

    /**
     * @param list<string> $keywords
     * @param array<string, float>|null $weights
     */
    public function __construct(
        public readonly float $threshold = 0.65,
        array $keywords = [],
        private readonly ?array $weights = null,
        ?HeadCache $heads = null,
    ) {
        $keywords = array_values(array_filter($keywords, static fn (string $k): bool => $k !== ''));
        $this->keywordRegex = $keywords === [] ? null
            : '/\b(' . implode('|', array_map(static fn (string $k): string => preg_quote($k, '/'), $keywords)) . ')\b/iu';
        $this->ownHeads = $heads !== null;
        $this->heads = $heads ?? HeadCache::shared();
    }

    public function accepts(Candidate $c): bool
    {
        $head = $this->heads->get($c->url);
        return $head !== null && $this->score($c->url, $head) >= $this->threshold;
    }

    public function forCrawl(Options $options): UrlFilter
    {
        if ($this->ownHeads) {
            return $this;
        }
        $bound = clone $this;
        $bound->heads = HeadCache::forOptions($options);
        $bound->ownHeads = true;
        return $bound;
    }

    /** @param iterable<string> $urls fetch heads concurrently before filtering */
    public function prefetch(iterable $urls): int
    {
        return $this->heads->prefetch($urls);
    }

    public function score(string $url, Head $head): float
    {
        $total = 0.0;
        $scores = $this->factors($url, $head);
        foreach ($this->weights ?? self::DEFAULT_WEIGHTS as $factor => $weight) {
            $total += $weight * ($scores[$factor] ?? 0.0);
        }
        return $total;
    }

    /** @return array<string, float> per-factor scores, 0..1 */
    public function factors(string $url, Head $head): array
    {
        return [
            'title_length' => self::titleLength($head->title ?? ''),
            'title_kw' => $this->keywordPresence($head->title ?? ''),
            'meta_description' => self::metaDescription($head->meta['description'] ?? ''),
            'canonical' => self::canonical($head->canonical() ?? ($head->meta['canonical'] ?? null), $url),
            'robot_ok' => stripos($head->meta['robots'] ?? '', 'noindex') === false ? 1.0 : 0.0,
            'schema_org' => $head->jsonld !== [] ? 1.0 : 0.0,
            'url_quality' => self::urlQuality($url),
        ];
    }

    public static function titleLength(string $title): float
    {
        $n = mb_strlen($title);
        return match (true) {
            $n >= 50 && $n <= 60 => 1.0,
            ($n >= 40 && $n < 50) || ($n > 60 && $n <= 70) => 0.7,
            default => 0.3,
        };
    }

    public function keywordPresence(string $text): float
    {
        if ($this->keywordRegex === null) {
            return 0.0;
        }
        return min((float) preg_match_all($this->keywordRegex, $text) * 0.3, 1.0);
    }

    public static function metaDescription(string $description): float
    {
        $n = mb_strlen($description);
        if ($n >= 140 && $n <= 160) {
            return 1.0;
        }
        return $n >= 120 && $n <= 200 ? 0.5 : 0.2;
    }

    public static function canonical(?string $canonical, string $url): float
    {
        if ($canonical === null || $canonical === '') {
            return 0.5;
        }
        return Url::normalize(Url::resolve($url, $canonical)) === Url::normalize($url) ? 1.0 : 0.2;
    }

    public static function urlQuality(string $url): float
    {
        $score = 1.0;
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        if (strlen($path) > 80) {
            $score *= 0.7;
        }
        if (preg_match('/\d{4}/', $path)) {
            $score *= 0.8;
        }
        if ((string) parse_url($url, PHP_URL_QUERY) !== '') {
            $score *= 0.6;
        }
        if (str_contains($path, '_')) {
            $score *= 0.9;
        }
        return $score;
    }
}
