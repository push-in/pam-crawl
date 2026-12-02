<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Html\Url;
use Pam\Crawl\Seed\Data;
use Pam\Crawl\Seed\ScoredLink;

/** crawl4ai CrawlState: knowledge base, pending links and the term statistics behind confidence. */
final class State
{
    /** @var array<string, true> normalized URL => true (successfully crawled) */
    public array $crawledUrls = [];
    /** @var array<string, true> normalized URL => true (attempted and failed) */
    public array $failedUrls = [];
    /** @var array<string, true> normalized redirect targets of crawled pages */
    public array $aliases = [];
    /** @var list<Document> */
    public array $knowledgeBase = [];
    /** @var array<string, ScoredLink> normalized URL => best preview */
    public array $pendingLinks = [];
    /** @var array<string, float|int|string|bool> */
    public array $metrics = [];
    /** @var array<string, int> */
    public array $termFrequencies = [];
    /** @var array<string, int> */
    public array $documentFrequencies = [];
    public int $totalDocuments = 0;
    /** @var list<int> */
    public array $newTermsHistory = [];
    /** @var list<string> */
    public array $crawlOrder = [];
    /** @var list<list<float>> embedding strategy: knowledge-base vectors (deduplicated) */
    public array $kbEmbeddings = [];
    /** @var list<list<float>> embedding strategy: query + expanded query vectors */
    public array $queryEmbeddings = [];
    /** @var list<string> embedding strategy: LLM query variations used for coverage (original excluded) */
    public array $expandedQueries = [];
    /** @var list<float> embedding strategy: distance from each query point to the nearest document */
    public array $semanticGaps = [];
    public string $embeddingModel = '';
    /** @var list<float> embedding strategy: confidence per round (not persisted) */
    public array $confidenceHistory = [];
    /** @var list<array<string, true>> per-document term sets (derived, not persisted) */
    private array $termSets = [];

    public function __construct(public string $query = '')
    {
    }

    public static function key(string $url): string
    {
        return Url::normalize($url);
    }

    public function crawled(string $url): bool
    {
        return isset($this->crawledUrls[self::key($url)]);
    }

    public function attempted(string $url): bool
    {
        $key = self::key($url);
        return isset($this->crawledUrls[$key]) || isset($this->failedUrls[$key]) || isset($this->aliases[$key]);
    }

    public function addPending(ScoredLink $link): void
    {
        $key = self::key($link->url);
        if ($this->attempted($link->url)) {
            return;
        }
        $current = $this->pendingLinks[$key] ?? null;
        if ($current === null || ($link->contextualScore ?? 0.0) > ($current->contextualScore ?? 0.0)) {
            $this->pendingLinks[$key] = $link;
        }
    }

    /** @return array<string, true> */
    public function termSet(int $index): array
    {
        if (!isset($this->termSets[$index])) {
            $this->termSets[$index] = array_fill_keys(StatisticalStrategy::tokenize($this->knowledgeBase[$index]->content ?? ''), true);
        }
        return $this->termSets[$index];
    }

    public function save(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }
        $data = [
            'crawled_urls' => array_keys($this->crawledUrls),
            'failed_urls' => array_keys($this->failedUrls),
            'aliases' => array_keys($this->aliases),
            'knowledge_base' => array_map(static fn (Document $d): array => $d->toArray(), $this->knowledgeBase),
            'pending_links' => array_values(array_map(static fn (ScoredLink $l): array => $l->toArray(), $this->pendingLinks)),
            'query' => $this->query,
            'metrics' => (object) $this->metrics,
            'term_frequencies' => (object) $this->termFrequencies,
            'document_frequencies' => (object) $this->documentFrequencies,
            'total_documents' => $this->totalDocuments,
            'new_terms_history' => $this->newTermsHistory,
            'crawl_order' => $this->crawlOrder,
            'kb_embeddings' => $this->kbEmbeddings === [] ? null : $this->kbEmbeddings,
            'query_embeddings' => $this->queryEmbeddings === [] ? null : $this->queryEmbeddings,
            'expanded_queries' => $this->expandedQueries,
            'semantic_gaps' => $this->semanticGaps,
            'embedding_model' => $this->embeddingModel,
        ];
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
        if ($json === false || file_put_contents($path . '.tmp', $json) === false || !rename($path . '.tmp', $path)) {
            throw new \RuntimeException('Cannot save adaptive state to ' . $path);
        }
    }

    public static function load(string $path): self
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read adaptive state ' . $path);
        }
        $data = Data::map(json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        $state = new self(Data::str($data['query'] ?? ''));
        $state->crawledUrls = array_fill_keys(Data::strings($data['crawled_urls'] ?? []), true);
        $state->failedUrls = array_fill_keys(Data::strings($data['failed_urls'] ?? []), true);
        $state->aliases = array_fill_keys(Data::strings($data['aliases'] ?? []), true);
        $state->knowledgeBase = array_map(static fn (mixed $d): Document => Document::fromArray(Data::map($d)), Data::items($data['knowledge_base'] ?? []));
        foreach (Data::items($data['pending_links'] ?? []) as $link) {
            $state->addPending(ScoredLink::fromArray(Data::map($link)));
        }
        $state->metrics = array_map(static fn (mixed $v): float|int|string|bool => is_int($v) || is_float($v) || is_string($v) || is_bool($v) ? $v : Data::float($v), Data::map($data['metrics'] ?? []));
        $state->termFrequencies = Data::intMap($data['term_frequencies'] ?? []);
        $state->documentFrequencies = Data::intMap($data['document_frequencies'] ?? []);
        $state->totalDocuments = Data::int($data['total_documents'] ?? 0);
        $state->newTermsHistory = Data::ints($data['new_terms_history'] ?? []);
        $state->crawlOrder = Data::strings($data['crawl_order'] ?? []);
        $state->kbEmbeddings = self::vectors($data['kb_embeddings'] ?? null);
        $state->queryEmbeddings = self::vectors($data['query_embeddings'] ?? null);
        $state->expandedQueries = Data::strings($data['expanded_queries'] ?? []);
        $state->semanticGaps = array_map(static fn (mixed $g): float => is_array($g) ? Data::float($g[1] ?? 0.0) : Data::float($g), Data::items($data['semantic_gaps'] ?? []));
        $state->embeddingModel = Data::str($data['embedding_model'] ?? '');
        return $state;
    }

    /** @return list<list<float>> */
    private static function vectors(mixed $rows): array
    {
        $out = [];
        foreach (Data::items($rows ?? []) as $row) {
            $out[] = array_map(static fn (mixed $v): float => Data::float($v), Data::items($row));
        }
        return $out;
    }
}
