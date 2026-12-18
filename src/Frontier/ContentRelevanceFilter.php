<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

use Pam\Crawl\Options;
use Pam\Crawl\Seed\Head;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai ContentRelevanceFilter: single-document BM25 of the query against
 * the target's head (title x3, description x2, keywords, all meta values) with
 * crawl4ai's simplified IDF log(2 / (tf + 0.5) + 1), k1 = 1.2, b = 0.75 and a
 * fixed average document length of 1000. Accepts when the score >= threshold.
 *
 * Cost: one head peek per new candidate (blocking, 3 s timeout) unless prefetched
 * through HeadCache. Unreachable URLs are rejected. Tokens are stemmed and
 * stop-word filtered (crawl4ai splits on whitespace), and the repeated title is
 * space-separated (crawl4ai glued the copies together).
 */
final class ContentRelevanceFilter implements NetworkFilter
{
    /** @var list<string> */
    private readonly array $terms;
    private HeadCache $heads;
    /** a HeadCache passed in (or bound to a crawl) is kept as is */
    private bool $ownHeads;

    /** @param string|list<string> $query */
    public function __construct(
        string|array $query,
        public readonly float $threshold,
        private readonly float $k1 = 1.2,
        private readonly float $b = 0.75,
        private readonly float $avgdl = 1000.0,
        ?HeadCache $heads = null,
    ) {
        $this->terms = array_values(array_unique(Tokenizer::tokens(is_array($query) ? implode(' ', $query) : $query)));
        $this->ownHeads = $heads !== null;
        $this->heads = $heads ?? HeadCache::shared();
    }

    public function accepts(Candidate $c): bool
    {
        $head = $this->heads->get($c->url);
        return $head !== null && $this->score($head) >= $this->threshold;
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

    public static function document(Head $head): string
    {
        $title = $head->title ?? '';
        $description = $head->meta['description'] ?? '';
        return implode(' ', [
            $title, $title, $title,
            $description, $description,
            $head->meta['keywords'] ?? '',
            implode(' ', $head->meta),
        ]);
    }

    public function score(Head $head): float
    {
        $tokens = Tokenizer::tokens(self::document($head));
        $length = count($tokens);
        $tf = array_count_values($tokens);
        $score = 0.0;
        foreach ($this->terms as $term) {
            $f = $tf[$term] ?? 0;
            $idf = log(2 / ($f + 0.5) + 1);
            $score += $idf * ($f * ($this->k1 + 1)) / ($f + $this->k1 * (1 - $this->b + $this->b * ($length / $this->avgdl)));
        }
        return $score;
    }
}
