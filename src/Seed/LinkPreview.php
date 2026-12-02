<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;
use Pam\Crawl\Page;
use Pam\Crawl\Result\Link;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai link_preview: pick a page's links (internal / external, include /
 * exclude globs, max_links), fetch every target's `<head>` concurrently (cached),
 * and score each link:
 *   intrinsic  = calculate_link_intrinsic_score (text, URL shape, attributes, page-term overlap), 0..10
 *   contextual = BM25 of the target head against the query, min-max normalized, 0..1
 *   total      = 0.7 * intrinsic + 0.3 * min(contextual * 10, 10) with a query, else intrinsic
 *
 *   $links = LinkPreview::of($page)->query('async tasks')->maxLinks(50)->links();
 *
 * Returns new ScoredLink objects sorted by total score; the Page is not modified.
 */
final readonly class LinkPreview
{
    private const string PUNCT = '.,!?;:"()[]{}';

    /**
     * @param list<string> $include
     * @param list<string> $exclude
     */
    private function __construct(
        private Page $page,
        private Options $options,
        private bool $internal = true,
        private bool $external = false,
        private array $include = [],
        private array $exclude = [],
        private int $maxLinks = 100,
        private ?string $query = null,
        private ?float $scoreThreshold = null,
        private int $concurrency = 10,
        private float $timeout = 5.0,
        private ?float $hitsPerSecond = null,
        private string|bool $cache = true,
        private bool $filterNonsense = true,
        private bool $preRank = false,
    ) {
    }

    public static function of(Page $page, Options $options = new Options()): self
    {
        return new self($page, $options);
    }

    public function internal(bool $include = true): self
    {
        return $this->with(['internal' => $include]);
    }

    public function external(bool $include = true): self
    {
        return $this->with(['external' => $include]);
    }

    /** fnmatch globs over the full URL; a link must match one. */
    public function include(string ...$patterns): self
    {
        return $this->with(['include' => [...$this->include, ...array_values($patterns)]]);
    }

    public function exclude(string ...$patterns): self
    {
        return $this->with(['exclude' => [...$this->exclude, ...array_values($patterns)]]);
    }

    public function maxLinks(int $max): self
    {
        return $this->with(['maxLinks' => max(0, $max)]);
    }

    public function query(?string $query): self
    {
        return $this->with(['query' => $query !== null && trim($query) !== '' ? $query : null]);
    }

    /** Drop links whose contextual score is below this (needs a query). */
    public function scoreThreshold(?float $threshold): self
    {
        return $this->with(['scoreThreshold' => $threshold]);
    }

    public function concurrency(int $concurrency): self
    {
        return $this->with(['concurrency' => max(1, $concurrency)]);
    }

    public function timeout(float $seconds): self
    {
        return $this->with(['timeout' => max(0.5, $seconds)]);
    }

    public function hitsPerSecond(?float $hits): self
    {
        return $this->with(['hitsPerSecond' => $hits]);
    }

    /** Head cache directory (true = ./.cache/seeder, false = off). */
    public function cache(string|bool $dir = true): self
    {
        return $this->with(['cache' => $dir]);
    }

    /** crawl4ai skips heads of utility URLs (login, cart, search...); they keep intrinsic scores only. */
    public function filterNonsense(bool $filter = true): self
    {
        return $this->with(['filterNonsense' => $filter]);
    }

    /**
     * When there are more links than maxLinks, preview the most promising ones (query overlap
     * with anchor text / title / URL, then intrinsic score) instead of the first ones in
     * document order (crawl4ai behaviour).
     */
    public function preRank(bool $preRank = true): self
    {
        return $this->with(['preRank' => $preRank]);
    }

    /** @return list<ScoredLink> highest total score first */
    public function links(): array
    {
        $selected = $this->select();
        if ($selected === []) {
            return [];
        }
        $seeds = [];
        $urls = array_map(static fn (Link $l): string => $l->url, $selected);
        if ($this->filterNonsense) {
            $urls = array_values(array_filter($urls, static fn (string $u): bool => !UrlSeeder::isNonsense($u)));
        }
        $seeder = UrlSeeder::list($urls, $this->options)->extractHead()->filterNonsense(false)
            ->concurrency($this->concurrency)->hitsPerSecond($this->hitsPerSecond)->timeout($this->timeout)->cache($this->cache);
        foreach ($seeder->stream() as $seed) {
            $seeds[$seed->originalUrl ?? $seed->url] = $seed;
        }
        if ($this->query !== null) {
            $scored = UrlSeeder::score(array_values($seeds), $this->query);
            $seeds = [];
            foreach ($scored as $seed) {
                $seeds[$seed->originalUrl ?? $seed->url] = $seed;
            }
        }

        $context = self::pageContext($this->page);
        $classes = $this->classes();
        $out = [];
        foreach ($selected as $link) {
            $seed = $seeds[$link->url] ?? null;
            $contextual = $this->query !== null && $seed !== null && $seed->valid() ? $seed->score : null;
            if ($this->scoreThreshold !== null && $this->query !== null && $seed !== null && ($contextual ?? 0.0) < $this->scoreThreshold) {
                // crawl4ai drops below-threshold heads; the link stays with intrinsic scoring only
                $seed = null;
                $contextual = null;
            }
            $intrinsic = self::intrinsicScore($link->text, $link->url, $link->title, $classes[$link->url] ?? '', $link->rel, $context);
            $out[] = new ScoredLink(
                $link,
                $seed?->head,
                $seed !== null ? $seed->status : SeedStatus::Unknown,
                $intrinsic,
                $contextual,
                self::totalScore($intrinsic, $contextual, $this->query !== null),
                $seed?->error,
                $seed !== null && $seed->url !== $link->url ? $seed->url : null,
            );
        }
        usort($out, static fn (ScoredLink $a, ScoredLink $b): int => $b->totalScore <=> $a->totalScore);
        return $out;
    }

    /**
     * crawl4ai extract_page_context: lower-cased term set from title + h1..h3 + meta description.
     * @return array{terms: array<string, true>, is_docs_site: bool, domain: string}
     */
    public static function pageContext(Page|string $titleOrPage, string $headlines = '', string $description = '', string $baseUrl = ''): array
    {
        if ($titleOrPage instanceof Page) {
            $page = $titleOrPage;
            $parts = [];
            foreach ($page->document->querySelectorAll('h1, h2, h3') as $h) {
                $parts[] = trim($h->textContent ?? '');
            }
            return self::pageContext($page->meta->title, implode(' ', $parts), $page->meta->description, $page->baseUrl);
        }
        $domain = strtolower((string) parse_url($baseUrl, PHP_URL_HOST) . (($port = parse_url($baseUrl, PHP_URL_PORT)) ? ':' . $port : ''));
        $isDocs = false;
        foreach (['docs.', 'api.', 'developer.', 'reference.'] as $indicator) {
            $isDocs = $isDocs || str_contains($domain, $indicator);
        }
        return ['terms' => self::words($titleOrPage . ' ' . $headlines . ' ' . $description), 'is_docs_site' => $isDocs, 'domain' => $domain];
    }

    /**
     * crawl4ai calculate_link_intrinsic_score, 0..10.
     * @param array{terms?: array<string, true>, is_docs_site?: bool} $context
     */
    public static function intrinsicScore(string $text, string $url, string $title = '', string $class = '', string $rel = '', array $context = []): float
    {
        $score = 0.0;
        if (mb_strlen(trim($title)) > 3) {
            $score += 1.0;
        }
        $class = strtolower($class);
        if (self::containsAny($class, ['nav', 'menu', 'primary', 'main', 'important'])) {
            $score += 1.5;
        }
        if (self::containsAny($class, ['ad', 'sponsor', 'track', 'promo', 'banner'])) {
            $score -= 1.0;
        }
        $rel = strtolower($rel);
        if (self::containsAny($rel, ['canonical', 'next', 'prev', 'chapter'])) {
            $score += 1.0;
        }
        if (self::containsAny($rel, ['nofollow', 'sponsored', 'ugc'])) {
            $score -= 0.5;
        }
        $lower = strtolower($url);
        if (self::containsAny($lower, ['/docs/', '/api/', '/guide/', '/tutorial/', '/reference/', '/manual/'])) {
            $score += 2.0;
        } elseif (self::containsAny($lower, ['/blog/', '/article/', '/post/', '/news/'])) {
            $score += 1.0;
        }
        if (self::containsAny($lower, ['/admin/', '/login/', '/cart/', '/checkout/', '/track/', '/click/'])) {
            $score -= 1.5;
        }
        $depth = substr_count($url, '/') - 2;
        if ($depth <= 2) {
            $score += 1.0;
        } elseif ($depth > 5) {
            $score -= 0.5;
        }
        if (str_starts_with($url, 'https://')) {
            $score += 0.5;
        }
        if ($text !== '') {
            $clean = trim($text);
            if (mb_strlen($clean) > 3) {
                $score += 1.0;
            }
            $words = count(preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if ($words >= 2) {
                $score += 0.5;
            }
            if ($words >= 4) {
                $score += 0.5;
            }
            if (in_array(mb_strtolower($clean), ['click here', 'read more', 'more info', 'link', 'here'], true)) {
                $score -= 1.0;
            }
            $terms = $context['terms'] ?? [];
            if ($terms !== []) {
                $linkWords = self::words($text);
                if ($linkWords !== []) {
                    $overlap = count(array_intersect_key($linkWords, $terms));
                    if ($overlap > 0) {
                        $score += $overlap / min(count($linkWords), 10) * 2.0;
                    }
                }
            }
            if (($context['is_docs_site'] ?? false) && self::containsAny(mb_strtolower($text), ['api', 'reference', 'guide', 'tutorial', 'example'])) {
                $score += 1.0;
            }
        }
        return max(0.0, min($score, 10.0));
    }

    /** crawl4ai calculate_total_score (link scoring enabled). */
    public static function totalScore(?float $intrinsic, ?float $contextual, bool $queryProvided): float
    {
        $i = $intrinsic ?? 0.0;
        if (!$queryProvided || $contextual === null) {
            return max(0.0, min($i, 10.0));
        }
        return max(0.0, min($i * 0.7 + min($contextual * 10.0, 10.0) * 0.3, 10.0));
    }

    /** @return list<Link> crawl4ai _filter_links: kinds, include/exclude globs, max_links, de-dup */
    private function select(): array
    {
        $links = [...($this->internal ? $this->page->links->internal : []), ...($this->external ? $this->page->links->external : [])];
        $links = array_filter($links, static fn (Link $l): bool => $l->url !== '');
        if ($this->include !== []) {
            $links = array_filter($links, fn (Link $l): bool => self::matchesAny($l->url, $this->include));
        }
        if ($this->exclude !== []) {
            $links = array_filter($links, fn (Link $l): bool => !self::matchesAny($l->url, $this->exclude));
        }
        $links = array_values($links);
        if ($this->preRank && $this->maxLinks > 0 && count($links) > $this->maxLinks) {
            $links = $this->rankCandidates($links);
        }
        if ($this->maxLinks > 0) {
            $links = array_slice($links, 0, $this->maxLinks);
        }
        $seen = [];
        $out = [];
        foreach ($links as $link) {
            if (!isset($seen[$link->url])) {
                $seen[$link->url] = true;
                $out[] = $link;
            }
        }
        return $out;
    }

    /**
     * @param list<Link> $links
     * @return list<Link>
     */
    private function rankCandidates(array $links): array
    {
        $query = $this->query !== null ? array_fill_keys(Tokenizer::tokens($this->query), true) : [];
        $context = self::pageContext($this->page);
        $scored = [];
        foreach ($links as $i => $link) {
            $overlap = 0.0;
            if ($query !== []) {
                $words = array_fill_keys(Tokenizer::tokens($link->text . ' ' . $link->title . ' ' . (string) parse_url($link->url, PHP_URL_PATH)), true);
                $overlap = count(array_intersect_key($query, $words)) / count($query);
            }
            $scored[] = [$link, $overlap * 10 + self::intrinsicScore($link->text, $link->url, $link->title, '', $link->rel, $context), $i];
        }
        usort($scored, static fn (array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
        return array_map(static fn (array $s): Link => $s[0], $scored);
    }

    /** @return array<string, string> link URL => class attribute of its first anchor */
    private function classes(): array
    {
        $out = [];
        foreach ($this->page->document->querySelectorAll('a[href][class]') as $a) {
            $url = Url::resolve($this->page->baseUrl, trim((string) $a->getAttribute('href')));
            $hash = strpos($url, '#');
            $url = $hash === false ? $url : substr($url, 0, $hash);
            $out[$url] ??= (string) $a->getAttribute('class');
        }
        return $out;
    }

    /** @param list<string> $patterns */
    private static function matchesAny(string $url, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (fnmatch($p, $url)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, true> Python `word.strip(punct).lower()` for words longer than 2 chars */
    private static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/\s+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = trim($word, self::PUNCT);
            if (mb_strlen($word) > 2) {
                $out[$word] = true;
            }
        }
        return $out;
    }

    /**
     * @param array{internal?: bool, external?: bool, include?: list<string>, exclude?: list<string>, maxLinks?: int,
     *     query?: ?string, scoreThreshold?: ?float, concurrency?: int, timeout?: float, hitsPerSecond?: ?float,
     *     cache?: string|bool, filterNonsense?: bool, preRank?: bool} $changes
     */
    private function with(array $changes): self
    {
        return new self(
            $this->page,
            $this->options,
            $changes['internal'] ?? $this->internal,
            $changes['external'] ?? $this->external,
            $changes['include'] ?? $this->include,
            $changes['exclude'] ?? $this->exclude,
            $changes['maxLinks'] ?? $this->maxLinks,
            array_key_exists('query', $changes) ? $changes['query'] : $this->query,
            array_key_exists('scoreThreshold', $changes) ? $changes['scoreThreshold'] : $this->scoreThreshold,
            $changes['concurrency'] ?? $this->concurrency,
            $changes['timeout'] ?? $this->timeout,
            array_key_exists('hitsPerSecond', $changes) ? $changes['hitsPerSecond'] : $this->hitsPerSecond,
            $changes['cache'] ?? $this->cache,
            $changes['filterNonsense'] ?? $this->filterNonsense,
            $changes['preRank'] ?? $this->preRank,
        );
    }
}
