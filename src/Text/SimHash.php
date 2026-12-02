<?php

declare(strict_types=1);

namespace Pam\Crawl\Text;

/** 64-bit SimHash over word 3-shingles: near-duplicate pages differ by only a few bits. */
final class SimHash
{
    public static function of(string $text): int
    {
        $tokens = Tokenizer::tokens($text, false, 2);
        $count = count($tokens);
        if ($count === 0) {
            return 0;
        }
        $vector = array_fill(0, 64, 0);
        $shingles = $count < 3 ? [implode(' ', $tokens)] : [];
        for ($i = 0; $i + 2 < $count; ++$i) {
            $shingles[] = $tokens[$i] . ' ' . $tokens[$i + 1] . ' ' . $tokens[$i + 2];
        }
        foreach (array_count_values($shingles) as $shingle => $weight) {
            $unpacked = unpack('J', hash('xxh64', (string) $shingle, true));
            $hash = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
            for ($bit = 0; $bit < 64; ++$bit) {
                $vector[$bit] += (($hash >> $bit) & 1) ? $weight : -$weight;
            }
        }
        $result = 0;
        for ($bit = 0; $bit < 64; ++$bit) {
            if ($vector[$bit] > 0) {
                $result |= 1 << $bit;
            }
        }
        return $result;
    }

    public static function distance(int $a, int $b): int
    {
        $x = $a ^ $b;
        $count = 0;
        if ($x < 0) {
            // count the sign bit apart: $x - 1 on PHP_INT_MIN would overflow to float
            $count = 1;
            $x &= PHP_INT_MAX;
        }
        while ($x !== 0) {
            $x &= $x - 1;
            ++$count;
        }
        return $count;
    }
}
