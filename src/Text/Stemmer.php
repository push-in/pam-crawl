<?php

declare(strict_types=1);

namespace Pam\Crawl\Text;

/** Porter (1980) English stemmer, compact implementation. Memoized: crawl text repeats words a lot. */
final class Stemmer
{
    /** @var array<string, string> */
    private static array $memo = [];

    public static function stem(string $word): string
    {
        if (strlen($word) <= 2 || !ctype_alpha($word)) {
            return $word;
        }
        if (isset(self::$memo[$word])) {
            return self::$memo[$word];
        }
        if (count(self::$memo) > 50_000) {
            self::$memo = [];
        }
        $w = $word;
        // 1a
        if (str_ends_with($w, 'sses')) { $w = substr($w, 0, -2); }
        elseif (str_ends_with($w, 'ies')) { $w = substr($w, 0, -2); }
        elseif (!str_ends_with($w, 'ss') && str_ends_with($w, 's')) { $w = substr($w, 0, -1); }
        // 1b
        $extra = false;
        if (str_ends_with($w, 'eed')) {
            if (self::m(substr($w, 0, -3)) > 0) { $w = substr($w, 0, -1); }
        } elseif (str_ends_with($w, 'ed') && self::hasVowel(substr($w, 0, -2))) {
            $w = substr($w, 0, -2); $extra = true;
        } elseif (str_ends_with($w, 'ing') && self::hasVowel(substr($w, 0, -3))) {
            $w = substr($w, 0, -3); $extra = true;
        }
        if ($extra) {
            if (str_ends_with($w, 'at') || str_ends_with($w, 'bl') || str_ends_with($w, 'iz')) { $w .= 'e'; }
            elseif (self::doubleConsonant($w) && !in_array(substr($w, -1), ['l', 's', 'z'], true)) { $w = substr($w, 0, -1); }
            elseif (self::m($w) === 1 && self::cvc($w)) { $w .= 'e'; }
        }
        // 1c
        if (str_ends_with($w, 'y') && self::hasVowel(substr($w, 0, -1))) { $w = substr($w, 0, -1) . 'i'; }
        // 2
        $w = self::replace($w, ['ational' => 'ate', 'tional' => 'tion', 'enci' => 'ence', 'anci' => 'ance', 'izer' => 'ize',
            'abli' => 'able', 'alli' => 'al', 'entli' => 'ent', 'eli' => 'e', 'ousli' => 'ous', 'ization' => 'ize',
            'ation' => 'ate', 'ator' => 'ate', 'alism' => 'al', 'iveness' => 'ive', 'fulness' => 'ful', 'ousness' => 'ous',
            'aliti' => 'al', 'iviti' => 'ive', 'biliti' => 'ble'], 0);
        // 3
        $w = self::replace($w, ['icate' => 'ic', 'ative' => '', 'alize' => 'al', 'iciti' => 'ic', 'ical' => 'ic', 'ful' => '', 'ness' => ''], 0);
        // 4
        foreach (['al', 'ance', 'ence', 'er', 'ic', 'able', 'ible', 'ant', 'ement', 'ment', 'ent', 'ion', 'ou', 'ism', 'ate', 'iti', 'ous', 'ive', 'ize'] as $suffix) {
            if (str_ends_with($w, $suffix)) {
                $stem = substr($w, 0, -strlen($suffix));
                if (self::m($stem) > 1 && ($suffix !== 'ion' || in_array(substr($stem, -1), ['s', 't'], true))) {
                    $w = $stem;
                }
                break;
            }
        }
        // 5
        if (str_ends_with($w, 'e')) {
            $stem = substr($w, 0, -1);
            $m = self::m($stem);
            if ($m > 1 || ($m === 1 && !self::cvc($stem))) { $w = $stem; }
        }
        if (self::m($w) > 1 && self::doubleConsonant($w) && str_ends_with($w, 'l')) { $w = substr($w, 0, -1); }
        return self::$memo[$word] = $w;
    }

    /** @param array<string, string> $rules */
    private static function replace(string $w, array $rules, int $minM): string
    {
        foreach ($rules as $suffix => $replacement) {
            if (str_ends_with($w, $suffix)) {
                $stem = substr($w, 0, -strlen($suffix));
                return self::m($stem) > $minM ? $stem . $replacement : $w;
            }
        }
        return $w;
    }

    private static function consonant(string $w, int $i): bool
    {
        $c = $w[$i];
        if (str_contains('aeiou', $c)) { return false; }
        if ($c === 'y') { return $i === 0 || !self::consonant($w, $i - 1); }
        return true;
    }

    private static function m(string $w): int
    {
        $n = 0;
        $prevVowel = false;
        for ($i = 0, $len = strlen($w); $i < $len; ++$i) {
            $vowel = !self::consonant($w, $i);
            if (!$vowel && $prevVowel) { ++$n; }
            $prevVowel = $vowel;
        }
        return $n;
    }

    private static function hasVowel(string $w): bool
    {
        for ($i = 0, $len = strlen($w); $i < $len; ++$i) {
            if (!self::consonant($w, $i)) { return true; }
        }
        return false;
    }

    private static function doubleConsonant(string $w): bool
    {
        $len = strlen($w);
        return $len >= 2 && $w[$len - 1] === $w[$len - 2] && self::consonant($w, $len - 1);
    }

    private static function cvc(string $w): bool
    {
        $len = strlen($w);
        return $len >= 3 && self::consonant($w, $len - 3) && !self::consonant($w, $len - 2)
            && self::consonant($w, $len - 1) && !in_array($w[$len - 1], ['w', 'x', 'y'], true);
    }
}
