<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai SlidingWindowChunking: windows of N words advancing by `step`; the tail is always covered. */
final readonly class SlidingWindow implements Chunker
{
    public function __construct(public int $windowSize = 100, public int $step = 50)
    {
        if ($windowSize < 1 || $step < 1) {
            throw new \InvalidArgumentException('windowSize and step must be >= 1');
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
        $i = 0;
        for ($i = 0; $i <= $n - $this->windowSize; $i += $this->step) {
            $out[] = implode(' ', array_slice($words, $i, $this->windowSize));
        }
        $last = $i - $this->step;
        if ($last + $this->windowSize < $n) {
            $out[] = implode(' ', array_slice($words, -$this->windowSize));
        }
        return $out;
    }
}
