<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Seed\ScoredLink;

/**
 * crawl4ai StatisticalStrategy (no LLM, no embeddings).
 *
 *   confidence  = 0.4 coverage + 0.3 consistency + 0.3 saturation (Config weights)
 *   coverage    = sqrt(mean over query terms of df/N * (1 + 0.5 * ln(1+tf)/ln(1+max_tf)))
 *   consistency = mean pairwise Jaccard of document term sets (1.0 below two documents)
 *   saturation  = 1 - new_terms(last) / new_terms(first), clamped to 0..1
 *   link score  = 0.5 relevance + 0.3 novelty + 0.2 authority (authority fixed at 1.0)
 */
final class StatisticalStrategy implements Strategy
{
    /**
     * crawl4ai `_tokenize`: punctuation to spaces, whitespace split, tokens longer than 2 chars.
     *
     * @return list<string>
     */
    public static function tokenize(string $text): array
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}_\s]/u', ' ', mb_strtolower($text));
        $out = [];
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (mb_strlen($token) > 2) {
                $out[] = $token;
            }
        }
        return $out;
    }

    public function start(State $state, Config $config, bool $resumed): void
    {
    }

    public function finish(State $state, Config $config): float
    {
        return $this->confidence($state, $config);
    }

    public function confidence(State $state, Config $config = new Config()): float
    {
        if ($state->knowledgeBase === [] && $state->totalDocuments === 0) {
            return 0.0;
        }
        $coverage = $this->coverage($state);
        $consistency = $this->consistency($state);
        $saturation = $this->saturation($state);
        $state->metrics['coverage'] = $coverage;
        $state->metrics['consistency'] = $consistency;
        $state->metrics['saturation'] = $saturation;
        return $config->coverageWeight * $coverage + $config->consistencyWeight * $consistency + $config->saturationWeight * $saturation;
    }

    public function coverage(State $state): float
    {
        if ($state->query === '' || $state->totalDocuments === 0) {
            return 0.0;
        }
        $terms = self::tokenize($state->query);
        if ($terms === []) {
            return 0.0;
        }
        $maxTf = $state->termFrequencies !== [] ? max($state->termFrequencies) : 1;
        $sum = 0.0;
        foreach ($terms as $term) {
            $tf = $state->termFrequencies[$term] ?? 0;
            $df = $state->documentFrequencies[$term] ?? 0;
            if ($df > 0) {
                $freq = $maxTf > 0 ? log(1 + $tf) / log(1 + $maxTf) : 0.0;
                $sum += ($df / $state->totalDocuments) * (1 + 0.5 * $freq);
            }
        }
        return min(1.0, sqrt($sum / count($terms)));
    }

    public function consistency(State $state): float
    {
        $n = count($state->knowledgeBase);
        if ($n < 2) {
            return 1.0;
        }
        $sum = 0.0;
        $pairs = 0;
        for ($i = 0; $i < $n; ++$i) {
            $a = $state->termSet($i);
            for ($j = $i + 1; $j < $n; ++$j) {
                $b = $state->termSet($j);
                if ($a !== [] && $b !== []) {
                    $shared = count(array_intersect_key($a, $b));
                    $sum += $shared / (count($a) + count($b) - $shared);
                    ++$pairs;
                }
            }
        }
        return $pairs > 0 ? $sum / $pairs : 0.0;
    }

    public function saturation(State $state): float
    {
        $history = $state->newTermsHistory;
        if (count($history) < 2) {
            return 0.0;
        }
        $recent = $history[count($history) - 1] > 0 ? $history[count($history) - 1] : 1;
        $initial = $history[0] > 0 ? $history[0] : 1;
        return max(0.0, min(1 - $recent / $initial, 1.0));
    }

    /** @return list<array{ScoredLink, float}> best first, crawled links skipped */
    public function rankLinks(State $state, Config $config = new Config()): array
    {
        $ranked = [];
        foreach ($state->pendingLinks as $link) {
            if ($state->attempted($link->url)) {
                continue;
            }
            $score = $config->relevanceWeight * $this->relevance($link, $state)
                + $config->noveltyWeight * $this->novelty($link, $state)
                + $config->authorityWeight * 1.0;
            $ranked[] = [$link, $score];
        }
        usort($ranked, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        return $ranked;
    }

    /** Contextual (head BM25) score when positive, else query-term overlap with the link's text. */
    public function relevance(ScoredLink $link, State $state): float
    {
        if ($state->query === '') {
            return 0.0;
        }
        $text = self::linkText($link);
        if ($text === '') {
            return 0.0;
        }
        if ($link->contextualScore !== null && $link->contextualScore > 0) {
            return $link->contextualScore;
        }
        $query = array_fill_keys(self::tokenize($state->query), true);
        if ($query === []) {
            return 0.0;
        }
        $terms = array_fill_keys(self::tokenize($text), true);
        return count(array_intersect_key($query, $terms)) / count($query);
    }

    /** Share of the link's preview terms not yet in the knowledge base (1.0 before the first page). */
    public function novelty(ScoredLink $link, State $state): float
    {
        if ($state->knowledgeBase === [] && $state->totalDocuments === 0) {
            return 1.0;
        }
        $terms = array_fill_keys(self::tokenize(self::linkText($link)), true);
        if ($terms === []) {
            return 0.5;
        }
        $new = 0;
        foreach ($terms as $term => $_) {
            if (!isset($state->termFrequencies[$term])) {
                ++$new;
            }
        }
        return $new / count($terms);
    }

    public function shouldStop(State $state, Config $config = new Config()): bool
    {
        return ($state->metrics['confidence'] ?? 0.0) >= $config->confidenceThreshold
            || count($state->crawledUrls) >= $config->maxPages
            || $state->pendingLinks === []
            || ($state->metrics['saturation'] ?? 0.0) >= $config->saturationThreshold;
    }

    /** @param list<Document> $documents */
    public function update(State $state, array $documents): void
    {
        foreach ($documents as $doc) {
            $before = count($state->termFrequencies);
            $terms = self::tokenize($doc->content);
            foreach ($terms as $term) {
                $state->termFrequencies[$term] = ($state->termFrequencies[$term] ?? 0) + 1;
            }
            foreach (array_unique($terms) as $term) {
                $state->documentFrequencies[$term] = ($state->documentFrequencies[$term] ?? 0) + 1;
            }
            $state->newTermsHistory[] = count($state->termFrequencies) - $before;
            ++$state->totalDocuments;
            $state->crawlOrder[] = $doc->url;
        }
    }

    /** Anchor text, title attribute and the target head's title / description / keywords. */
    private static function linkText(ScoredLink $link): string
    {
        $parts = [$link->link->text, $link->link->title];
        if ($link->head !== null) {
            $parts[] = $link->head->title ?? '';
            $parts[] = $link->head->meta['description'] ?? '';
            $parts[] = $link->head->meta['keywords'] ?? '';
        }
        return mb_strtolower(trim(implode(' ', array_filter($parts, static fn (string $p): bool => $p !== ''))));
    }
}
