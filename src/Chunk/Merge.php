<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai utils.merge_chunks: packs documents into ~targetTokens chunks with optional token overlap. */
final class Merge
{
    /**
     * @param iterable<string> $docs
     * @param (callable(string): list<string>)|null $splitter defaults to whitespace split
     * @return list<string>
     */
    public static function chunks(iterable $docs, int $targetTokens, int $overlap = 0, float $wordTokenRate = 1.3, ?callable $splitter = null): array
    {
        $targetTokens = max(1, $targetTokens);
        $splitter ??= Words::of(...);
        $all = [];
        $total = 0;
        foreach ($docs as $doc) {
            $tokens = $splitter($doc);
            $count = (int) (count($tokens) * $wordTokenRate);
            if ($count > 0) {
                $all[] = $tokens;
                $total += $count;
            }
        }
        if ($total === 0) {
            return [];
        }
        $numChunks = max(1, intdiv($total + $targetTokens - 1, $targetTokens));
        $chunks = array_fill(0, $numChunks, []);
        $current = 0;
        $size = 0;
        foreach ($all as $tokens) {
            foreach ($tokens as $token) {
                if ($size >= $targetTokens && $current < $numChunks - 1) {
                    if ($overlap > 0) {
                        $carry = array_slice($chunks[$current], -$overlap);
                        ++$current;
                        array_push($chunks[$current], ...$carry);
                        $size = count($carry);
                    } else {
                        ++$current;
                        $size = 0;
                    }
                }
                $chunks[$current][] = $token;
                ++$size;
            }
        }
        $out = [];
        foreach ($chunks as $chunk) {
            if ($chunk !== []) {
                $out[] = implode(' ', $chunk);
            }
        }
        return $out;
    }
}
