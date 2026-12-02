<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Crawler;
use Pam\Crawl\Options;
use Pam\Crawl\Page;
use Pam\Crawl\Seed\Data;
use Pam\Crawl\Seed\LinkPreview;
use Pam\Crawl\Seed\Relevance;
use Pam\Crawl\Seed\ScoredLink;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai AdaptiveCrawler with the statistical strategy: crawl from a start
 * page, preview each page's internal links (heads + BM25 vs the query), and keep
 * following the best-ranked links until the knowledge base is judged sufficient
 * (confidence >= threshold), saturated, out of links, or out of budget.
 *
 *   $adaptive = new AdaptiveCrawler(new Config(maxPages: 10));
 *   $state = $adaptive->digest('https://docs.python.org/3/library/asyncio.html', 'task cancellation timeout');
 *   foreach ($adaptive->relevantContent(3) as $hit) { echo $hit['url'], ' ', $hit['score'], "\n"; }
 *
 * With Config(strategy: 'embedding') confidence and link ranking come from
 * EmbeddingStrategy (LLM query expansion + embeddings) instead of term statistics.
 *
 * Each round's top-k links are fetched concurrently (crawl4ai awaited them as
 * separate crawls); link heads are cached on disk, so shared navigation links
 * are previewed once.
 */
final class AdaptiveCrawler
{
    private ?State $state = null;
    private readonly Strategy $strategy;

    public function __construct(
        private readonly Config $config = new Config(),
        private readonly Options $options = new Options(),
        /** head cache for link previews: true = ./.cache/seeder, false = off, or a directory */
        private readonly string|bool $cache = true,
        ?Strategy $strategy = null,
    ) {
        $config->validate();
        $this->strategy = $strategy ?? match ($config->strategy) {
            'embedding' => new EmbeddingStrategy($config),
            default => new StatisticalStrategy(),
        };
    }

    public function digest(string $startUrl, string $query, ?string $resumeFrom = null): State
    {
        if ($resumeFrom !== null) {
            $this->state = State::load($resumeFrom);
            $this->state->query = $query;
        } else {
            $this->state = new State($query);
        }
        $state = $this->state;
        $this->strategy->start($state, $this->config, $resumeFrom !== null);

        if (!$state->attempted($startUrl)) {
            $this->absorb([$startUrl], $query);
        }

        $depth = 0;
        while ($depth < $this->config->maxDepth) {
            $state->metrics['confidence'] = $this->strategy->confidence($state, $this->config);
            if ($this->strategy->shouldStop($state, $this->config)) {
                break;
            }
            $ranked = $this->strategy->rankLinks($state, $this->config);
            if ($ranked === [] || $ranked[0][1] < $this->config->minGainThreshold) {
                break;
            }
            $room = $this->config->maxPages - count($state->crawledUrls);
            $batch = [];
            foreach ($ranked as [$link]) {
                if (count($batch) >= min($this->config->topKLinks, $room)) {
                    break;
                }
                if (!$state->attempted($link->url)) {
                    $batch[] = $link->url;
                }
            }
            if ($batch === []) {
                break;
            }
            $this->absorb($batch, $query);
            ++$depth;
            if ($this->config->saveState && $this->config->statePath !== null) {
                $state->save($this->config->statePath);
            }
        }

        $state->metrics['confidence'] = $this->strategy->finish($state, $this->config);
        $state->metrics['pages_crawled'] = count($state->crawledUrls);
        $state->metrics['depth_reached'] = $depth;
        if ($this->config->saveState && $this->config->statePath !== null) {
            $state->save($this->config->statePath);
        }
        return $state;
    }

    public function state(): ?State
    {
        return $this->state;
    }

    public function confidence(): float
    {
        return (float) ($this->state?->metrics['confidence'] ?? 0.0);
    }

    /** @return array<string, int|float> */
    public function coverageStats(): array
    {
        $state = $this->state;
        if ($state === null) {
            return [];
        }
        return [
            'pages_crawled' => count($state->crawledUrls),
            'total_content_length' => array_sum(array_map(static fn (Document $d): int => strlen($d->content), $state->knowledgeBase)),
            'unique_terms' => count($state->termFrequencies),
            'total_terms' => array_sum($state->termFrequencies),
            'pending_links' => count($state->pendingLinks),
            'confidence' => $this->confidence(),
            'coverage' => (float) ($state->metrics['coverage'] ?? 0.0),
            'consistency' => (float) ($state->metrics['consistency'] ?? 0.0),
            'saturation' => (float) ($state->metrics['saturation'] ?? 0.0),
        ];
    }

    public function isSufficient(): bool
    {
        return $this->confidence() >= $this->config->confidenceThreshold;
    }

    /**
     * Knowledge base as JSONL, one document per line (crawl4ai export format).
     * @return int documents written
     */
    public function exportKnowledgeBase(string $path): int
    {
        $state = $this->state;
        if ($state === null || $state->knowledgeBase === []) {
            return 0;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }
        $fp = @fopen($path, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('Cannot write ' . $path);
        }
        $order = array_flip($state->crawlOrder);
        try {
            foreach ($state->knowledgeBase as $doc) {
                $line = $doc->toArray() + [
                    'success' => true,
                    'query' => $state->query,
                    'crawl_metadata' => [
                        'crawl_order' => isset($order[$doc->url]) ? $order[$doc->url] + 1 : 0,
                        'confidence_at_crawl' => (float) ($state->metrics['confidence'] ?? 0.0),
                        'total_documents' => $state->totalDocuments,
                    ],
                ];
                fwrite($fp, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
        } finally {
            fclose($fp);
        }
        return count($state->knowledgeBase);
    }

    /** @return int documents imported (appended to the knowledge base, statistics updated) */
    public function importKnowledgeBase(string $path): int
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            throw new \RuntimeException('File not found: ' . $path);
        }
        $docs = [];
        $query = null;
        try {
            while (($line = fgets($fp)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    throw new \UnexpectedValueException('Knowledge base line is not a JSON object: ' . $path);
                }
                $data = Data::map($data);
                $query ??= is_string($data['query'] ?? null) ? $data['query'] : null;
                $docs[] = Document::fromArray($data);
            }
        } finally {
            fclose($fp);
        }
        $this->state ??= new State($query ?? '');
        foreach ($docs as $doc) {
            $this->state->knowledgeBase[] = $doc;
            $this->state->crawledUrls[State::key($doc->url)] = true;
        }
        $this->strategy->update($this->state, $docs);
        $this->state->metrics['confidence'] = $this->strategy->confidence($this->state, $this->config);
        return count($docs);
    }

    /**
     * Knowledge-base documents ranked by BM25 (Lucene IDF) of their Markdown against the query.
     * @return list<array{url: string, score: float, content: string, index: int}>
     */
    public function relevantContent(int $topK = 5): array
    {
        $state = $this->state;
        if ($state === null || $state->knowledgeBase === []) {
            return [];
        }
        $docs = array_map(static fn (Document $d): array => Tokenizer::tokens($d->content), $state->knowledgeBase);
        // Lucene IDF: stays positive for the small collections an adaptive crawl builds
        $scores = Relevance::lucene($docs, Tokenizer::tokens($state->query));
        $out = [];
        foreach ($state->knowledgeBase as $i => $doc) {
            $out[] = ['url' => $doc->url, 'score' => $scores[$i], 'content' => $doc->content, 'index' => $i];
        }
        usort($out, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_slice($out, 0, max(0, $topK));
    }

    public function strategy(): Strategy
    {
        return $this->strategy;
    }

    /**
     * Fetch pages concurrently, preview their internal links, and fold the
     * successful ones into the state.
     * @param list<string> $urls
     */
    private function absorb(array $urls, string $query): void
    {
        $state = $this->state;
        \assert($state !== null);
        $documents = [];
        $done = [];
        foreach ((new Crawler($urls, $this->options))->concurrency(max(1, count($urls)), $this->options->perHost)->stream() as $page) {
            $done[State::key($page->url)] = true;
            unset($state->pendingLinks[State::key($page->url)]);
            if (!$page->ok || !$page->response->isHtml()) {
                $state->failedUrls[State::key($page->url)] = true;
                continue;
            }
            $documents[] = $this->document($page);
            $state->crawledUrls[State::key($page->url)] = true;
            if ($page->finalUrl !== $page->url) {
                $state->aliases[State::key($page->finalUrl)] = true;
            }
            foreach ($this->preview($page, $query) as $link) {
                $state->addPending($link);
            }
            $page->free();
        }
        foreach ($urls as $url) {
            if (!isset($done[State::key($url)])) {
                $state->failedUrls[State::key($url)] = true;
            }
        }
        foreach ($documents as $doc) {
            $state->knowledgeBase[] = $doc;
        }
        $this->strategy->update($state, $documents);
    }

    private function document(Page $page): Document
    {
        return new Document(
            $page->url,
            $page->markdown->raw,
            ['title' => $page->meta->title, 'description' => $page->meta->description, 'status' => $page->status, 'final_url' => $page->finalUrl],
            $page->links->urls(internalOnly: true),
            gmdate('c'),
        );
    }

    /** @return list<ScoredLink> internal links whose head could be fetched (crawl4ai keeps only those) */
    private function preview(Page $page, string $query): array
    {
        $links = LinkPreview::of($page, $this->options)
            ->internal()->external(false)
            ->query($query)
            ->maxLinks($this->config->linkPreviewMaxLinks)
            ->preRank($this->config->preRankLinks)
            ->concurrency($this->config->linkPreviewConcurrency)
            ->timeout($this->config->linkPreviewTimeout)
            ->cache($this->cache)
            ->links();
        return array_values(array_filter($links, static fn (ScoredLink $l): bool => $l->head !== null));
    }
}
