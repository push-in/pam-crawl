<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Text\Bm25;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai GET /ask: BM25 search over this package's own documentation (README and
 * Markdown docs, split at headings) and code (one chunk per class: docblock, declaration
 * and public method signatures), so AI assistants can pull library context.
 * Chunks are built once per worker.
 */
final class Docs
{
    /** @var array<string, array{doc: list<string>, code: list<string>}> root => chunks */
    private static array $cache = [];

    public function __construct(private readonly string $root = __DIR__ . '/../..')
    {
    }

    /**
     * @param string $type code | doc | all
     * @return array<string, mixed> crawl4ai shape: {doc_results, code_results} or, without a query, {doc_context, code_context}
     */
    public function ask(?string $query, string $type = 'all', float $scoreRatio = 0.5, int $maxResults = 20): array
    {
        if (!in_array($type, ['code', 'doc', 'all'], true)) {
            throw new \InvalidArgumentException('context_type must be code, doc or all.');
        }
        $chunks = $this->chunks();
        $out = [];
        if ($query === null || trim($query) === '') {
            if ($type !== 'code') {
                $out['doc_context'] = implode("\n\n", $chunks['doc']);
            }
            if ($type !== 'doc') {
                $out['code_context'] = implode("\n\n", $chunks['code']);
            }
            return $out;
        }
        $terms = Tokenizer::tokens($query);
        $scoreRatio = max(0.0, min(1.0, $scoreRatio));
        $maxResults = max(1, $maxResults);
        if ($type !== 'doc') {
            $out['code_results'] = self::search($chunks['code'], $terms, $scoreRatio, $maxResults, false);
        }
        if ($type !== 'code') {
            $out['doc_results'] = self::search($chunks['doc'], $terms, $scoreRatio, $maxResults, true);
        }
        return $out;
    }

    /** @return array{doc: list<string>, code: list<string>} */
    public function chunks(): array
    {
        if (isset(self::$cache[$this->root])) {
            return self::$cache[$this->root];
        }
        $doc = [];
        $files = [$this->root . '/README.md', ...(glob($this->root . '/docs/*.md') ?: [])];
        foreach ($files as $file) {
            $text = is_file($file) ? (string) file_get_contents($file) : '';
            foreach (self::sections($text) as $section) {
                $doc[] = $section;
            }
        }
        $code = [];
        $it = is_dir($this->root . '/src') ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/src', \FilesystemIterator::SKIP_DOTS)) : [];
        $paths = [];
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            $chunk = self::outline((string) file_get_contents($path));
            if ($chunk !== '') {
                $code[] = $chunk;
            }
        }
        return self::$cache[$this->root] = ['doc' => $doc, 'code' => $code];
    }

    /**
     * Markdown split before each heading (code fences respected).
     * @return list<string>
     */
    public static function sections(string $markdown): array
    {
        $sections = [];
        $current = [];
        $fence = false;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fence = !$fence;
            }
            if (!$fence && preg_match('/^#{1,4}\s/', $line) === 1 && trim(implode("\n", $current)) !== '') {
                $sections[] = trim(implode("\n", $current));
                $current = [];
            }
            $current[] = $line;
        }
        if (trim(implode("\n", $current)) !== '') {
            $sections[] = trim(implode("\n", $current));
        }
        return $sections;
    }

    /** Class docblock + declaration + public method signatures (with their docblocks). */
    public static function outline(string $php): string
    {
        if (preg_match('/^namespace\s+([^;]+);/m', $php, $ns) !== 1
            || preg_match('/(\/\*\*(?:(?!\*\/).)*\*\/\s*)?(?:#\[[^\n]*\]\s*)*((?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+\w+[^{]*)/s', $php, $m) !== 1) {
            return '';
        }
        $out = ['namespace ' . $ns[1] . ';', trim($m[1]) . "\n" . trim($m[2])];
        preg_match_all('/(\/\*\*(?:(?!\*\/).)*\*\/\s*)?\n\s*(public\s+(?:static\s+)?function\s+\w+\s*\([^{;]*?\)\s*(?::\s*[^{;\n]+)?)/s', $php, $methods, PREG_SET_ORDER);
        foreach ($methods as $method) {
            $doc = trim($method[1]);
            $out[] = ($doc !== '' ? '    ' . $doc . "\n" : '') . '    ' . trim((string) preg_replace('/\s+/', ' ', $method[2])) . ';';
        }
        return implode("\n", array_filter($out, static fn (string $l): bool => trim($l) !== ''));
    }

    /**
     * @param list<string> $chunks
     * @param list<string> $terms
     * @return list<array{text: string, score: float}>
     */
    private static function search(array $chunks, array $terms, float $ratio, int $max, bool $neighbours): array
    {
        if ($chunks === [] || $terms === []) {
            return [];
        }
        $scores = (new Bm25(array_map(static fn (string $c): array => Tokenizer::tokens($c), $chunks)))->scores($terms);
        $top = array_reduce($scores, static fn (float $carry, float $s): float => max($carry, $s), 0.0);
        if ($top <= 0.0) {
            return [];
        }
        $cutoff = $top * $ratio;
        $picked = array_keys(array_filter($scores, static fn (float $s): bool => $s >= $cutoff && $s > 0.0));
        if ($neighbours) {
            // crawl4ai keeps the sections around each hit, in document order
            $set = [];
            foreach ($picked as $i) {
                foreach ([$i - 1, $i, $i + 1] as $j) {
                    if ($j >= 0 && $j < count($chunks)) {
                        $set[$j] = true;
                    }
                }
            }
            $picked = array_keys($set);
            sort($picked);
        } else {
            usort($picked, static fn (int $a, int $b): int => $scores[$b] <=> $scores[$a]);
        }
        return array_map(static fn (int $i): array => ['text' => $chunks[$i], 'score' => round($scores[$i], 4)], array_slice($picked, 0, $max));
    }
}
