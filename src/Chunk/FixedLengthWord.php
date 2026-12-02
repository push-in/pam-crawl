<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai FixedLengthWordChunking: consecutive chunks of N words. */
final readonly class FixedLengthWord implements Chunker
{
    public function __construct(public int $chunkSize = 100)
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('chunkSize must be >= 1');
        }
    }

    public function chunk(string $text): array
    {
        $words = Words::of($text);
        $out = [];
        for ($i = 0, $n = count($words); $i < $n; $i += $this->chunkSize) {
            $out[] = implode(' ', array_slice($words, $i, $this->chunkSize));
        }
        return $out;
    }
}
