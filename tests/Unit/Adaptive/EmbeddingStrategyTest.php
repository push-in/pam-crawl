<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Adaptive;

use Pam\Crawl\Adaptive\AdaptiveCrawler;
use Pam\Crawl\Adaptive\Config;
use Pam\Crawl\Adaptive\Document;
use Pam\Crawl\Adaptive\EmbeddingStrategy;
use Pam\Crawl\Adaptive\State;
use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config as LlmConfig;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Llm\HttpRequest;
use Pam\Crawl\Llm\HttpResponse;
use Pam\Crawl\Result\Link;
use Pam\Crawl\Seed\Head;
use Pam\Crawl\Seed\ScoredLink;
use Pam\Crawl\Tests\Unit\Llm\Fake;
use Pam\Crawl\Llm\Value;
use PHPUnit\Framework\TestCase;

final class EmbeddingStrategyTest extends TestCase
{
    /**
     * Topic vector: [async, loop, cooking, other].
     *
     * @return list<float>
     */
    public static function vector(string $text): array
    {
        $t = strtolower($text);
        return [
            substr_count($t, 'async') + 0.05,
            substr_count($t, 'loop') + 0.05,
            substr_count($t, 'cook') + 0.05,
            0.05,
        ];
    }

    /**
     * @param list<string>|null $variations null = chat fails
     * @return array{EmbeddingStrategy, Fake}
     */
    private static function strategy(?array $variations, Config $config = new Config(strategy: 'embedding')): array
    {
        $fake = new Fake(static function (HttpRequest $r) use ($variations): HttpResponse|string {
            if (str_ends_with($r->url, '/chat/completions') || str_ends_with($r->url, '/api/chat')) {
                return $variations === null ? new HttpResponse(400, '{"error":{"message":"no model"}}') : Fake::openai((string) json_encode(['queries' => $variations]));
            }
            $data = [];
            foreach ((array) $r->json()['input'] as $i => $text) {
                $data[] = ['index' => $i, 'embedding' => self::vector(Value::str($text))];
            }
            return (string) json_encode(['data' => $data]);
        });
        $strategy = new EmbeddingStrategy(
            $config,
            new Embeddings(new LlmConfig('ollama/nomic-embed-text'), $fake),
            new Client(new LlmConfig('ollama/qwen', backoffMaxAttempts: 1), $fake),
            new \Random\Randomizer(new \Random\Engine\Mt19937(42)),
        );
        return [$strategy, $fake];
    }

    public function testQueryExpansionSplitsTrainAndValidation(): void
    {
        $variations = array_map(static fn (int $i): string => "async loop variation $i", range(1, 13));
        [$strategy, $fake] = self::strategy($variations);
        $state = new State('async event loop');
        $strategy->start($state, new Config(strategy: 'embedding'), false);

        $chat = $fake->requests[0]->json();
        self::assertStringStartsWith("Generate 13 variations of this query that explore different aspects: 'async event loop'", Value::str(Value::at($chat, 'messages', 0, 'content')));
        self::assertSame('json', $chat['format'] ?? null); // Ollama native JSON mode
        self::assertCount(2, $strategy->validationQueries);
        self::assertCount(11, $state->expandedQueries);
        self::assertCount(12, $state->queryEmbeddings);
        self::assertSame(self::vector('async event loop'), $state->queryEmbeddings[0]);
        self::assertSame([], array_intersect($strategy->validationQueries, $state->expandedQueries));
        self::assertSame('ollama/nomic-embed-text', $state->embeddingModel);

        // resumed with embeddings: no new LLM call
        $before = count($fake->requests);
        $strategy->start($state, new Config(strategy: 'embedding'), true);
        self::assertCount($before, $fake->requests);
    }

    public function testLlmFailureFallsBackToTheQuery(): void
    {
        [$strategy] = self::strategy(null);
        $state = new State('async loop');
        $strategy->start($state, new Config(strategy: 'embedding'), false);
        self::assertSame([], $state->expandedQueries);
        self::assertCount(1, $state->queryEmbeddings);
    }

    public function testUpdateDeduplicatesAndConfidenceIsMeanBestCosine(): void
    {
        [$strategy] = self::strategy(['async loops', 'loop async', 'cook']);
        $state = new State('async loop');
        $strategy->start($state, new Config(strategy: 'embedding'), false);
        $docs = [new Document('https://d/1', 'async async loop'), new Document('https://d/2', 'cooking recipes cook')];
        $state->knowledgeBase = $docs;
        $strategy->update($state, $docs);
        self::assertCount(2, $state->kbEmbeddings);
        self::assertSame(['https://d/1', 'https://d/2'], $state->crawlOrder);

        // near-duplicate of d/1 is crawled but adds no embedding
        $dup = [new Document('https://d/3', 'async async loop ')];
        $strategy->update($state, $dup);
        self::assertCount(2, $state->kbEmbeddings);
        self::assertSame(['https://d/1', 'https://d/2'], $state->crawlOrder);

        $expected = 0.0;
        foreach ($state->queryEmbeddings as $q) {
            $best = -INF;
            foreach ($state->kbEmbeddings as $d) {
                $best = max($best, Embeddings::cosine($q, $d));
            }
            $expected += $best;
        }
        $expected /= count($state->queryEmbeddings);
        self::assertEqualsWithDelta($expected, $strategy->confidence($state), 1e-6);
        self::assertArrayHasKey('median_best_similarity', $state->metrics);
        $gaps = $strategy->coverageGaps($state);
        self::assertCount(count($state->queryEmbeddings), $gaps);
        self::assertEqualsWithDelta(1 - Embeddings::cosine($state->queryEmbeddings[0], self::vector('async async loop')), $gaps[0], 1e-6);
    }

    public function testRankLinksPrefersGapFillingLinks(): void
    {
        [$strategy] = self::strategy(['async loop tutorial', 'event loop async', 'async loop guide']);
        $state = new State('async loop');
        $strategy->start($state, new Config(strategy: 'embedding'), false);
        $state->kbEmbeddings = [self::vector('cooking')];
        $state->crawledUrls['https://x.com/'] = true;
        $state->addPending(new ScoredLink(new Link('https://x.com/recipes', 'More cooking')));
        $state->addPending(new ScoredLink(new Link('https://x.com/async', 'Async loop basics'), new Head('Async', meta: ['description' => 'event loop'])));
        $state->addPending(new ScoredLink(new Link('https://x.com/empty', '')));
        $ranked = $strategy->rankLinks($state);
        self::assertCount(2, $ranked); // the link without text is skipped
        self::assertSame('https://x.com/async', $ranked[0][0]->url);
        self::assertGreaterThan(0.5, $ranked[0][1]);
        self::assertSame(0.0, $ranked[1][1]);
        self::assertCount(count($state->queryEmbeddings), $state->semanticGaps);
    }

    public function testStopCriteriaAndQualityConfidence(): void
    {
        $config = new Config(strategy: 'embedding', maxPages: 10);
        [$strategy] = self::strategy(['async loop a', 'async loop b', 'async loop c', 'async loop d']);
        $state = new State('async loop');
        $strategy->start($state, $config, false);
        $state->crawledUrls['https://x.com/'] = true;
        $state->addPending(new ScoredLink(new Link('https://x.com/n', 'next')));

        $state->metrics['confidence'] = 0.05;
        self::assertTrue($strategy->shouldStop($state, $config));
        self::assertSame('below_minimum_relevance_threshold', $state->metrics['stopped_reason']);

        unset($state->metrics['stopped_reason'], $state->metrics['is_irrelevant']);
        $state->kbEmbeddings = [self::vector('async loop')];
        $state->metrics['confidence'] = 0.9;
        self::assertFalse($strategy->shouldStop($state, $config)); // first point of the learning curve
        self::assertTrue($strategy->shouldStop($state, $config)); // no improvement + validation passes
        self::assertSame('converged_validated', $state->metrics['stopped_reason']);
        self::assertGreaterThan(0.3, $state->metrics['validation_confidence']);
        self::assertTrue($strategy->validationPassed);

        $final = $strategy->finish($state, $config);
        self::assertGreaterThan(0.7, $state->metrics['learning_score']);
        self::assertSame(0.95, $final);

        $budget = new State('q');
        $budget->crawledUrls = array_fill_keys(array_map(static fn (int $i): string => "u$i", range(1, 10)), true);
        $budget->metrics['confidence'] = 0.5;
        self::assertTrue($strategy->shouldStop($budget, $config));
    }

    public function testCrawlerSelectsStrategyAndStatePersistsEmbeddings(): void
    {
        $crawler = new AdaptiveCrawler(new Config(strategy: 'embedding', embeddingLlmConfig: new LlmConfig('ollama/nomic-embed-text')), cache: false);
        self::assertInstanceOf(EmbeddingStrategy::class, $crawler->strategy());

        $state = new State('q');
        $state->kbEmbeddings = [[0.1, 0.2]];
        $state->queryEmbeddings = [[0.3, 0.4]];
        $state->expandedQueries = ['q2'];
        $state->semanticGaps = [0.5];
        $state->embeddingModel = 'ollama/nomic-embed-text';
        $state->metrics['stopped_reason'] = 'converged_validated';
        $path = sys_get_temp_dir() . '/pam-crawl-emb-state-' . getmypid() . '.json';
        try {
            $state->save($path);
            $loaded = State::load($path);
        } finally {
            @unlink($path);
        }
        self::assertSame([[0.1, 0.2]], $loaded->kbEmbeddings);
        self::assertSame([[0.3, 0.4]], $loaded->queryEmbeddings);
        self::assertSame(['q2'], $loaded->expandedQueries);
        self::assertSame([0.5], $loaded->semanticGaps);
        self::assertSame('ollama/nomic-embed-text', $loaded->embeddingModel);
        self::assertSame('converged_validated', $loaded->metrics['stopped_reason']);

        $this->expectException(\InvalidArgumentException::class);
        (new Config(strategy: 'llm'))->validate();
    }

    public function testConfigWithKeepsEmbeddingFields(): void
    {
        $config = (new Config())->with(['strategy' => 'embedding', 'nQueryVariations' => 4, 'embeddingOverlapThreshold' => 0.9]);
        self::assertSame('embedding', $config->strategy);
        self::assertSame(4, $config->nQueryVariations);
        self::assertSame(0.9, $config->embeddingOverlapThreshold);
        self::assertSame(20, $config->maxPages);
        $this->expectException(\Error::class);
        (new Config())->with(['nope' => 1]);
    }
}
