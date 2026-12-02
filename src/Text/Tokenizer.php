<?php

declare(strict_types=1);

namespace Pam\Crawl\Text;

/** Unicode-aware tokenizer for relevance scoring: lower-case, accent-fold, stop words, optional stemming. */
final class Tokenizer
{
    private const array STOP = ['the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'any', 'can', 'had', 'her', 'was', 'one',
        'our', 'out', 'has', 'his', 'how', 'its', 'may', 'new', 'now', 'see', 'two', 'who', 'did', 'get', 'him', 'let', 'say',
        'she', 'too', 'use', 'this', 'that', 'with', 'from', 'they', 'will', 'would', 'there', 'their', 'what', 'about', 'which',
        'when', 'make', 'like', 'time', 'just', 'know', 'take', 'into', 'your', 'some', 'could', 'them', 'than', 'then', 'also',
        'been', 'were', 'have', 'more', 'only', 'other', 'these', 'those', 'such', 'here', 'very', 'over', 'most', 'each',
        'does', 'should', 'where', 'while', 'being', 'both', 'after', 'before', 'between', 'under', 'again', 'once', 'same',
        // pt
        'que', 'para', 'com', 'uma', 'por', 'mais', 'como', 'mas', 'foi', 'ele', 'das', 'tem', 'seu', 'sua', 'ser', 'quando',
        'muito', 'nos', 'estao', 'tambem', 'pelo', 'pela', 'ate', 'isso', 'ela', 'entre', 'depois', 'sem', 'mesmo', 'aos',
        'seus', 'quem', 'nas', 'esse', 'eles', 'voce', 'essa', 'num', 'nem', 'suas', 'meu', 'minha', 'numa', 'pelos', 'elas',
        'qual', 'nao', 'dos', 'sao', 'este', 'esta', 'isto', 'aquilo', 'ainda', 'onde', 'cada',
        // es
        'los', 'las', 'del', 'por', 'una', 'con', 'para', 'como', 'pero', 'sus', 'este', 'esta', 'entre', 'cuando', 'muy',
        'sin', 'sobre', 'tambien', 'hasta', 'donde', 'desde', 'todo', 'nos', 'durante', 'todos', 'uno', 'les', 'contra',
        'otros', 'ese', 'eso', 'ante', 'ellos', 'esto', 'antes', 'algunos', 'unos', 'otro', 'otras', 'otra', 'tanto', 'esa'];

    /** @var array<string, true>|null */
    private static ?array $stop = null;

    /** @return list<string> */
    public static function tokens(string $text, bool $stem = true, int $minLength = 3): array
    {
        self::$stop ??= array_fill_keys(self::STOP, true);
        $text = mb_strtolower($text);
        if (preg_match('/[^\x00-\x7F]/', $text) && function_exists('transliterator_transliterate')) {
            $folded = \transliterator_transliterate('NFD; [:Nonspacing Mark:] Remove; NFC', $text);
            $text = is_string($folded) ? $folded : $text;
        }
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (mb_strlen($token) < $minLength || isset(self::$stop[$token]) || ctype_digit($token) && strlen($token) < 4) {
                continue;
            }
            $out[] = $stem && ctype_alpha($token) ? Stemmer::stem($token) : $token;
        }
        return $out;
    }
}
