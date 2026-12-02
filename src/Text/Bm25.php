<?php

declare(strict_types=1);

namespace Pam\Crawl\Text;

/** Okapi BM25 (k1=1.5, b=0.75, epsilon floor 0.25 like rank_bm25.BM25Okapi). */
final class Bm25
{
    /** @var list<array<string, int>> */
    private array $tf = [];
    /** @var list<int> */
    private array $lengths = [];
    /** @var array<string, float> */
    private array $idf = [];
    private float $avgdl = 0.0;

    /** @param list<list<string>> $documents */
    public function __construct(array $documents, private readonly float $k1 = 1.5, private readonly float $b = 0.75, float $epsilon = 0.25)
    {
        $df = [];
        foreach ($documents as $tokens) {
            $counts = array_count_values($tokens);
            $this->tf[] = $counts;
            $this->lengths[] = count($tokens);
            foreach ($counts as $term => $_) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }
        $n = count($documents);
        $this->avgdl = $n > 0 ? array_sum($this->lengths) / $n : 0.0;
        $sum = 0.0;
        $negative = [];
        foreach ($df as $term => $freq) {
            $idf = log(($n - $freq + 0.5) / ($freq + 0.5));
            $this->idf[$term] = $idf;
            $sum += $idf;
            if ($idf < 0) {
                $negative[] = $term;
            }
        }
        $floor = $df !== [] ? $epsilon * ($sum / count($df)) : 0.0;
        foreach ($negative as $term) {
            $this->idf[$term] = $floor;
        }
    }

    /**
     * @param list<string> $query
     * @return list<float>
     */
    public function scores(array $query): array
    {
        $scores = [];
        $query = array_unique($query);
        foreach ($this->tf as $i => $counts) {
            $norm = $this->k1 * (1 - $this->b + $this->b * ($this->avgdl > 0 ? $this->lengths[$i] / $this->avgdl : 0));
            $score = 0.0;
            foreach ($query as $term) {
                $f = $counts[$term] ?? 0;
                if ($f > 0) {
                    $score += ($this->idf[$term] ?? 0.0) * ($f * ($this->k1 + 1)) / ($f + $norm);
                }
            }
            $scores[] = $score;
        }
        return $scores;
    }
}
