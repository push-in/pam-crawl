<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Page;
use Pam\Crawl\Text\Hierarchical;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai CosineStrategy: split the page into chunks, optionally keep the chunks most
 * similar to a semantic filter, embed them, cluster with hierarchical agglomerative
 * clustering on cosine distance (SciPy-compatible linkage + fcluster), drop clusters under
 * the word threshold and return one block per cluster.
 *
 *   $blocks = new CosineExtraction(new Embeddings(new Config('ollama/nomic-embed-text')), semanticFilter: 'pricing')->extract($page);
 *   // [['index' => 1, 'tags' => ['plan', 'month', 'team'], 'content' => '...'], ...]
 *
 * Embeddings come from any provider the Embeddings client speaks instead of a local
 * sentence-transformers model. Tags are the cluster's top_k distinctive terms (TF-IDF across
 * clusters) instead of crawl4ai's Reuters topic classifier.
 */
final class CosineExtraction
{
    /** crawl4ai ExtractionStrategy.DEL */
    public const string DEL = '<|DEL|>';

    public readonly Embeddings $embeddings;
    public readonly Input $input;

    public function __construct(
        Embeddings|Config|string $embeddings = 'ollama/nomic-embed-text',
        public readonly ?string $semanticFilter = null,
        public readonly int $wordCountThreshold = 10,
        public readonly float $maxDist = 0.2,
        public readonly string $linkageMethod = 'ward',
        public readonly int $topK = 3,
        public readonly float $simThreshold = 0.3,
        Input|string $input = Input::Markdown,
    ) {
        if (!in_array($linkageMethod, Hierarchical::METHODS, true)) {
            throw new \InvalidArgumentException("Unknown linkage method \"$linkageMethod\" (use " . implode(', ', Hierarchical::METHODS) . ')');
        }
        $this->embeddings = Embeddings::of($embeddings);
        $this->input = Input::of($input);
    }

    /** @return list<array{index: int, tags: list<string>, content: string}> */
    public function extract(Page $page): array
    {
        return $this->extractString($this->input->read($page), $page->url);
    }

    /**
     * crawl4ai `run`: sections are processed together.
     *
     * @param list<string> $sections
     * @return list<array{index: int, tags: list<string>, content: string}>
     */
    public function run(string $url, array $sections): array
    {
        return $this->extractString(implode(self::DEL, $sections), $url);
    }

    /**
     * crawl4ai `extract`: chunks are split on DEL, or on blank lines for raw text.
     *
     * @return list<array{index: int, tags: list<string>, content: string}>
     */
    public function extractString(string $content, string $url = ''): array
    {
        $chunks = explode(self::DEL, $content);
        if (count($chunks) === 1) {
            $chunks = array_values(array_filter(array_map(trim(...), explode("\n\n", $content)), static fn (string $c): bool => $c !== ''));
        }
        $chunks = $this->filterDocuments($chunks, $this->semanticFilter);
        if ($chunks === []) {
            return [];
        }
        $labels = Hierarchical::cluster($this->embeddings->embedMany($chunks), $this->maxDist, $this->linkageMethod);
        $clusters = [];
        foreach ($labels as $i => $label) {
            $clusters[$label][] = $chunks[$i];
        }
        ksort($clusters);
        $blocks = [];
        foreach ($clusters as $label => $texts) {
            $text = implode(' ', $texts);
            if (count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []) >= $this->wordCountThreshold) {
                $blocks[] = ['index' => (int) $label, 'tags' => [], 'content' => $text];
            }
        }
        $tags = self::tags(array_column($blocks, 'content'), $this->topK);
        foreach ($blocks as $i => $block) {
            $blocks[$i]['tags'] = $tags[$i];
        }
        return $blocks;
    }

    /**
     * crawl4ai `filter_documents_embeddings`: chunks with similarity >= simThreshold to the
     * filter, topped up with the next most similar ones to at least `atLeastK`, capped at
     * `atLeastK` (which drops to half the chunks for short pages).
     *
     * @param list<string> $documents
     * @return list<string>
     */
    public function filterDocuments(array $documents, ?string $semanticFilter, int $atLeastK = 20): array
    {
        if ($semanticFilter === null || $semanticFilter === '' || $documents === []) {
            return $documents;
        }
        if (count($documents) < $atLeastK) {
            $atLeastK = max(1, intdiv(count($documents), 2));
        }
        $vectors = $this->embeddings->embedMany([$semanticFilter, ...$documents]);
        $query = $vectors[0];
        $vectors = array_slice($vectors, 1);
        $kept = [];
        $rest = [];
        foreach ($documents as $i => $doc) {
            $sim = Embeddings::cosine($query, $vectors[$i]);
            if ($sim >= $this->simThreshold) {
                $kept[] = $doc;
            } else {
                $rest[] = [$doc, $sim, $i];
            }
        }
        if (count($kept) < $atLeastK) {
            usort($rest, static fn (array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
            foreach (array_slice($rest, 0, $atLeastK - count($kept)) as [$doc]) {
                $kept[] = $doc;
            }
        }
        return array_slice($kept, 0, $atLeastK);
    }

    /**
     * Top terms per block by TF-IDF across blocks.
     *
     * @param list<string> $texts
     * @return list<list<string>>
     */
    public static function tags(array $texts, int $topK): array
    {
        $tfs = [];
        $df = [];
        foreach ($texts as $i => $text) {
            $tf = array_count_values(Tokenizer::tokens($text, false, 3));
            $tfs[$i] = $tf;
            foreach ($tf as $term => $_) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }
        $n = count($texts);
        $out = [];
        foreach ($tfs as $tf) {
            $scores = [];
            foreach ($tf as $term => $count) {
                if (is_numeric($term)) {
                    continue;
                }
                $scores[(string) $term] = $count * (log(($n + 1) / ($df[$term] + 1)) + 1.0);
            }
            uksort($scores, static fn (string $a, string $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);
            $out[] = array_slice(array_keys($scores), 0, max(0, $topK));
        }
        return $out;
    }
}
