<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/**
 * crawl4ai RegexChunking: successively splits on each pattern (default: blank line).
 * Patterns are Python-style (no delimiters); delimited PCRE patterns are accepted as is.
 */
final readonly class Regex implements Chunker
{
    /** @var list<string> */
    public array $patterns;

    /** @param array<array-key, string> $patterns */
    public function __construct(array $patterns = ['\n\n'])
    {
        $this->patterns = array_map(
            static fn (string $p): string => @preg_match($p, '') !== false ? $p : '~' . str_replace('~', '\~', $p) . '~u',
            array_values($patterns),
        );
    }

    public function chunk(string $text): array
    {
        $parts = [$text];
        foreach ($this->patterns as $pattern) {
            $next = [];
            foreach ($parts as $part) {
                foreach (preg_split($pattern, $part) ?: [$part] as $piece) {
                    $next[] = $piece;
                }
            }
            $parts = $next;
        }
        return $parts;
    }
}
