<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai TopicSegmentationChunking without NLTK: a TextTiling-style segmenter.
 * Lexical cohesion (cosine of stemmed term counts) is measured across every paragraph
 * gap using `blockTokens` tokens on each side; gaps whose depth score is a local peak
 * above max(mean - std/2, mean) become topic boundaries. Text without paragraph
 * breaks is tiled on sentence groups instead.
 */
final readonly class TopicSegmentation implements Chunker
{
    public function __construct(
        public int $blockTokens = 100,
        public int $numKeywords = 3,
        public int $minSegmentTokens = 20,
    ) {
    }

    public function chunk(string $text): array
    {
        $units = array_values(array_filter(array_map('trim', preg_split('/\n[ \t]*\n/u', $text) ?: []), static fn ($p) => $p !== ''));
        $glue = "\n\n";
        if (count($units) < 3) {
            $units = (new Sentence())->chunk($text);
            $glue = ' ';
        }
        if (count($units) < 3) {
            return trim($text) === '' ? [] : [trim($text)];
        }
        $tokens = array_map(static fn (string $u) => Tokenizer::tokens($u), $units);
        $gaps = count($units) - 1;
        $scores = [];
        for ($g = 0; $g < $gaps; ++$g) {
            $scores[] = self::cosine($this->window($tokens, $g, -1), $this->window($tokens, $g + 1, 1));
        }
        $depths = [];
        foreach ($scores as $g => $score) {
            $left = $score;
            for ($i = $g - 1; $i >= 0 && $scores[$i] >= $left; --$i) {
                $left = $scores[$i];
            }
            $right = $score;
            for ($i = $g + 1; $i < $gaps && $scores[$i] >= $right; ++$i) {
                $right = $scores[$i];
            }
            $depths[] = ($left - $score) + ($right - $score);
        }
        $mean = array_sum($depths) / $gaps;
        $std = sqrt(array_sum(array_map(static fn ($d) => ($d - $mean) ** 2, $depths)) / $gaps);
        // Hearst's liberal cutoff (mean - std/2) over-segments short texts; also require the
        // gap to be a local depth peak and above the mean depth
        $cutoff = max($mean - $std / 2, $mean);

        $segments = [];
        $current = [];
        $currentTokens = 0;
        foreach ($units as $i => $unit) {
            $current[] = $unit;
            $currentTokens += count($tokens[$i]);
            $peak = $i < $gaps && ($depths[$i - 1] ?? -1) <= $depths[$i] && ($depths[$i + 1] ?? -1) <= $depths[$i];
            if ($peak && $depths[$i] > 0 && $depths[$i] > $cutoff && $currentTokens >= $this->minSegmentTokens) {
                $segments[] = implode($glue, $current);
                $current = [];
                $currentTokens = 0;
            }
        }
        if ($current !== []) {
            if ($segments !== [] && $currentTokens < $this->minSegmentTokens) {
                $segments[count($segments) - 1] .= $glue . implode($glue, $current);
            } else {
                $segments[] = implode($glue, $current);
            }
        }
        return $segments;
    }

    /** @return list<array{0: string, 1: list<string>}> segments with their top keywords */
    public function chunkWithTopics(string $text): array
    {
        return array_map(fn (string $s) => [$s, $this->keywords($s)], $this->chunk($text));
    }

    /** @return list<string> most frequent non-stop-word terms */
    public function keywords(string $text): array
    {
        $counts = array_count_values(Tokenizer::tokens($text, false));
        arsort($counts);
        return array_map('strval', array_slice(array_keys($counts), 0, $this->numKeywords));
    }

    /**
     * Up to blockTokens tokens walking from unit $from in direction $dir.
     * @param list<list<string>> $tokens
     * @return array<string, int>
     */
    private function window(array $tokens, int $from, int $dir): array
    {
        $bag = [];
        $taken = 0;
        for ($i = $from; $i >= 0 && $i < count($tokens) && $taken < $this->blockTokens; $i += $dir) {
            foreach ($tokens[$i] as $t) {
                $bag[$t] = ($bag[$t] ?? 0) + 1;
                if (++$taken >= $this->blockTokens) {
                    break;
                }
            }
        }
        return $bag;
    }

    /**
     * @param array<string, int> $a
     * @param array<string, int> $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = 0;
        foreach ($a as $t => $n) {
            $dot += $n * ($b[$t] ?? 0);
        }
        $na = sqrt(array_sum(array_map(static fn ($n) => $n * $n, $a)));
        $nb = sqrt(array_sum(array_map(static fn ($n) => $n * $n, $b)));
        return $na > 0 && $nb > 0 ? $dot / ($na * $nb) : 0.0;
    }
}
