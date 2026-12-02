<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai OverlappingWindowChunking: windows of N words, each overlapping the previous by `overlap` words. */
final readonly class OverlappingWindow implements Chunker
{
    public function __construct(public int $windowSize = 1000, public int $overlap = 100)
    {
        if ($windowSize < 1 || $overlap < 0 || $overlap >= $windowSize) {
            throw new \InvalidArgumentException('Need windowSize >= 1 and 0 <= overlap < windowSize');
        }
    }

    public function chunk(string $text): array
    {
        $words = Words::of($text);
        $n = count($words);
        if ($n <= $this->windowSize) {
            return [$text];
        }
        $out = [];
        $start = 0;
        while ($start < $n) {
            $end = $start + $this->windowSize;
            $out[] = implode(' ', array_slice($words, $start, $this->windowSize));
            if ($end >= $n) {
                break;
            }
            $start = $end - $this->overlap;
        }
        return $out;
    }
}
