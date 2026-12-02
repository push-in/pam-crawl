<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Text\Bm25;
use Pam\Crawl\Text\Tokenizer;

/** Query relevance used by the seeder, link preview and domain mapper (crawl4ai scoring helpers). */
final class Relevance
{
    /**
     * crawl4ai `_calculate_bm25_score`: BM25 of each document against the query,
     * min-max normalized to 0..1 (all equal => 0.5). Tokens are stemmed and
     * stop-word filtered, so "pricing" matches "prices".
     *
     * @param list<string> $documents
     * @return list<float>
     */
    public static function bm25(string $query, array $documents): array
    {
        $n = count($documents);
        $terms = Tokenizer::tokens($query);
        if ($n === 0 || $terms === []) {
            return array_fill(0, $n, 0.0);
        }
        $tokenized = array_map(static fn (string $d): array => Tokenizer::tokens($d), $documents);
        if (array_sum(array_map(count(...), $tokenized)) === 0) {
            return array_fill(0, $n, 0.0);
        }
        $scores = (new Bm25($tokenized))->scores($terms);
        if ($n > 1 && $scores !== [] && max($scores) === min($scores)) {
            // tiny corpora: BM25Okapi floors the IDF of terms present in half the documents to ~0;
            // re-rank with the always-positive Lucene IDF instead of returning a flat 0.5
            $scores = self::lucene($tokenized, $terms);
        }
        return self::normalize($scores);
    }

    /**
     * BM25 with the Lucene IDF ln(1 + (N - df + 0.5) / (df + 0.5)), which stays positive
     * for small collections (k1 = 1.5, b = 0.75).
     *
     * @param list<list<string>> $documents tokenized
     * @param list<string> $terms tokenized query
     * @return list<float>
     */
    public static function lucene(array $documents, array $terms, float $k1 = 1.5, float $b = 0.75): array
    {
        $n = count($documents);
        $tf = array_map(array_count_values(...), $documents);
        $lengths = array_map(count(...), $documents);
        $avg = $n > 0 ? array_sum($lengths) / $n : 0.0;
        $terms = array_values(array_unique($terms));
        $idf = [];
        foreach ($terms as $term) {
            $df = 0;
            foreach ($tf as $counts) {
                $df += isset($counts[$term]) ? 1 : 0;
            }
            $idf[$term] = log(1 + ($n - $df + 0.5) / ($df + 0.5));
        }
        $scores = [];
        foreach ($tf as $i => $counts) {
            $norm = $k1 * (1 - $b + $b * ($avg > 0 ? $lengths[$i] / $avg : 0.0));
            $score = 0.0;
            foreach ($terms as $term) {
                $f = $counts[$term] ?? 0;
                if ($f > 0) {
                    $score += $idf[$term] * $f * ($k1 + 1) / ($f + $norm);
                }
            }
            $scores[] = $score;
        }
        return $scores;
    }

    /**
     * @param list<float> $scores
     * @return list<float>
     */
    public static function normalize(array $scores): array
    {
        if ($scores === []) {
            return [];
        }
        $min = min($scores);
        $max = max($scores);
        if ($max === $min) {
            return array_fill(0, count($scores), 0.5);
        }
        return array_map(static fn (float $s): float => ($s - $min) / ($max - $min), $scores);
    }

    /**
     * crawl4ai `_calculate_url_relevance_score`: string matching of the query
     * against domain labels, path segments and query parameters, plus a
     * trigram Jaccard bonus; harmonically weighted, capped at 1.0.
     */
    public static function url(string $query, string $url): float
    {
        $q = strtolower($query);
        $p = parse_url($url);
        if (!is_array($p)) {
            return 0.0;
        }
        $domain = str_replace('www.', '', strtolower(($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '')));
        $parts = explode('.', $domain);
        foreach (explode('/', trim($p['path'] ?? '', '/')) as $segment) {
            if ($segment !== '') {
                $parts[] = $segment;
            }
        }
        foreach (($p['query'] ?? '') !== '' ? explode('&', $p['query']) : [] as $param) {
            if (str_contains($param, '=')) {
                array_push($parts, ...explode('=', $param, 2));
            }
        }
        $parts = array_map(strtolower(...), $parts);

        $scores = [];
        foreach ($parts as $part) {
            if ($q !== '' && str_contains($part, $q)) {
                $scores[] = 1.0;
            } elseif (str_contains($q, $part)) {
                $scores[] = 0.9;
            }
        }
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $best = null;
            foreach ($parts as $part) {
                if (str_contains($part, $token)) {
                    $s = 0.7 * (strlen($token) / strlen($part));
                } elseif (str_contains($token, $part)) {
                    $s = $part === '' ? 0.0 : 0.6 * (strlen($part) / strlen($token));
                } else {
                    continue;
                }
                $best = $best === null ? $s : max($best, $s);
            }
            if ($best !== null) {
                $scores[] = $best;
            }
        }
        $urlText = implode(' ', $parts);
        if (strlen($q) >= 3 && strlen($urlText) >= 3) {
            $a = self::trigrams($q);
            $b = self::trigrams($urlText);
            $union = count($a + $b);
            if ($a !== [] && $b !== [] && $union > 0) {
                $scores[] = 0.5 * (count(array_intersect_key($a, $b)) / $union);
            }
        }
        if ($scores === []) {
            return 0.0;
        }
        rsort($scores);
        $sum = 0.0;
        $weights = 0.0;
        foreach ($scores as $i => $s) {
            $w = 1 / ($i + 1);
            $sum += $s * $w;
            $weights += $w;
        }
        return min($sum / $weights, 1.0);
    }

    /** @return array<string, true> */
    private static function trigrams(string $text): array
    {
        $out = [];
        for ($i = 0, $n = strlen($text) - 2; $i < $n; ++$i) {
            $out[substr($text, $i, 3)] = true;
        }
        return $out;
    }
}
