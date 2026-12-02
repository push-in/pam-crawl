<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/**
 * crawl4ai NlpSentenceChunking without NLTK: a rule-based splitter on . ! ? … (and CJK 。！？)
 * that keeps abbreviations (Mr., e.g., Jan., Dr., Sra.), initials (J. R. R.), decimals,
 * ellipses inside sentences and closing quotes/brackets together. Blank lines always split.
 */
final readonly class Sentence implements Chunker
{
    private const array ABBREVIATIONS = ['mr', 'mrs', 'ms', 'dr', 'prof', 'sr', 'sra', 'srta', 'jr', 'st', 'mt', 'vs', 'etc',
        'e.g', 'i.e', 'cf', 'al', 'inc', 'ltd', 'co', 'corp', 'llc', 'dept', 'univ', 'fig', 'figs', 'eq', 'no', 'nos', 'vol',
        'vols', 'pp', 'p', 'ed', 'eds', 'rev', 'gen', 'gov', 'sen', 'rep', 'col', 'lt', 'sgt', 'capt', 'cmdr', 'adm', 'hon',
        'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'mon', 'tue', 'wed', 'thu', 'fri',
        'sat', 'sun', 'approx', 'est', 'min', 'max', 'misc', 'ave', 'blvd', 'rd', 'u.s', 'u.k', 'a.m', 'p.m', 'ph.d', 'b.sc',
        'm.sc', 'dra', 'exmo', 'exma', 'av', 'pág', 'pag', 'cap', 'art', 'obs', 'tel', 'ex', 'aprox', 'núm', 'num', 'ud', 'uds'];

    /** @var array<string, true> */
    private array $abbreviations;

    /** @param list<string> $extraAbbreviations lower-case, without the trailing dot */
    public function __construct(array $extraAbbreviations = [])
    {
        $this->abbreviations = array_fill_keys([...self::ABBREVIATIONS, ...$extraAbbreviations], true);
    }

    public function chunk(string $text): array
    {
        $out = [];
        foreach (preg_split('/\n[ \t]*\n/u', $text) ?: [] as $paragraph) {
            foreach ($this->split($paragraph) as $sentence) {
                $sentence = trim($sentence);
                if ($sentence !== '') {
                    $out[] = $sentence;
                }
            }
        }
        return $out;
    }

    /** @return list<string> */
    private function split(string $text): array
    {
        // candidate boundary: terminal punctuation, optional closers, whitespace, then a sentence start
        $pattern = '/([.!?…]+|[。！？]+)(["\'”’)\]»]*)(\s+)(?=["\'“‘(\[«¿¡]*[\p{Lu}\p{N}\p{Lo}])|([。！？]+)(?=\S)/u';
        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [$text];
        }
        $out = [];
        $start = 0;
        foreach ($matches as $m) {
            $offset = $m[0][1];
            if (isset($m[4]) && $m[4][1] >= 0) {
                $cut = $offset + strlen($m[4][0]);
            } else {
                $punct = $m[1][0] ?? '';
                if ($punct === '.' && $this->isAbbreviation(substr($text, $start, $offset - $start))) {
                    continue;
                }
                $cut = $offset + strlen($punct) + strlen($m[2][0] ?? '');
            }
            $out[] = substr($text, $start, $cut - $start);
            $start = $cut;
        }
        $out[] = substr($text, $start);
        return $out;
    }

    private function isAbbreviation(string $before): bool
    {
        if (!preg_match('/([\p{L}.]+)$/u', $before, $m)) {
            return false;
        }
        $word = mb_strtolower(rtrim($m[1], '.'));
        if ($word === '') {
            return false;
        }
        // single initial ("J." in "J. Smith"), dotted acronyms ("U.S.")
        if (mb_strlen($word) === 1 && preg_match('/\p{Lu}$/u', $m[1])) {
            return true;
        }
        if (isset($this->abbreviations[$word])) {
            return true;
        }
        return (bool) preg_match('/^(\p{L}\.)+\p{L}$/u', $word);
    }
}
