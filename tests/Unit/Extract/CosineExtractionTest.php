<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Extract;

use Pam\Crawl\Extract\CosineExtraction;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Llm\HttpRequest;
use Pam\Crawl\Tests\Unit\Llm\Fake;
use Pam\Crawl\Text\Hierarchical;
use Pam\Crawl\Llm\Value;
use PHPUnit\Framework\TestCase;

final class CosineExtractionTest extends TestCase
{
    /** 14 points around 3 centres (numpy RandomState(7)); labels below are SciPy 1.8 fcluster output. */
    private const array X = [[1.7866, -1.0002, 0.6106, 0.4615, -0.9244, 0.7122], [-0.0168, -2.2625, 0.8758, -0.2004, -0.2581, -0.3173], [0.2454, 0.114, -0.8206, -1.2658, -0.168, -0.1079], [1.269, 0.0458, 0.651, 0.2922, -0.4947, -0.0609], [0.1979, -2.0182, 0.4197, -0.0306, -0.4913, 0.6151], [0.5996, -0.445, 0.4265, -1.3702, 0.5901, 0.2123], [1.6442, -0.5743, -0.4694, 0.5831, -0.8221, 0.4196], [-0.13, -2.422, 0.9828, 1.1953, -0.7596, -0.483], [0.0875, -0.6289, -0.3478, -1.8662, 1.0788, 0.025], [1.7286, 0.0374, 0.559, 0.3331, -0.6727, 0.2593], [-0.0684, -2.377, 1.2468, 0.9135, -0.48, -0.4948], [0.4367, -0.4681, -0.3476, -0.9993, 1.0899, 0.3582], [1.8826, -0.2291, 0.0285, 0.381, -1.0247, -0.0175], [0.7901, -1.4506, 0.8979, 0.4353, -0.928, -0.0405]];

    /** @return iterable<string, array{string, float, list<int>}> */
    public static function scipy(): iterable
    {
        yield 'ward 0.2' => ['ward', 0.2, [6, 3, 2, 5, 3, 1, 6, 4, 1, 5, 4, 1, 6, 4]];
        yield 'ward 0.5' => ['ward', 0.5, [4, 3, 2, 4, 3, 1, 4, 3, 1, 4, 3, 1, 4, 3]];
        yield 'average 0.2' => ['average', 0.2, [3, 4, 2, 3, 4, 1, 3, 4, 1, 3, 4, 1, 3, 4]];
        yield 'average 0.5' => ['average', 0.5, [2, 3, 1, 2, 3, 1, 2, 3, 1, 2, 3, 1, 2, 3]];
        yield 'complete 0.2' => ['complete', 0.2, [6, 3, 2, 5, 3, 1, 6, 4, 1, 5, 4, 1, 6, 4]];
        yield 'complete 0.5' => ['complete', 0.5, [3, 2, 1, 3, 2, 1, 3, 2, 1, 3, 2, 1, 3, 2]];
        yield 'single 0.2' => ['single', 0.2, [1, 1, 3, 1, 1, 2, 1, 1, 2, 1, 1, 2, 1, 1]];
        yield 'weighted 0.5' => ['weighted', 0.5, [2, 3, 1, 2, 3, 1, 2, 3, 1, 2, 3, 1, 2, 3]];
    }

    /** @param list<int> $expected */
    #[\PHPUnit\Framework\Attributes\DataProvider('scipy')]
    public function testHierarchicalMatchesScipy(string $method, float $t, array $expected): void
    {
        self::assertSame($expected, Hierarchical::cluster(self::X, $t, $method));
    }

    public function testLinkageMatrixShape(): void
    {
        $z = Hierarchical::linkage(Hierarchical::cosineDistances([[1.0, 0.0], [0.9, 0.1], [0.0, 1.0]]), 3, 'average');
        self::assertCount(2, $z);
        self::assertSame([0, 1], [$z[0][0], $z[0][1]]);
        self::assertSame(2, $z[0][3]);
        self::assertSame([2, 3, 3], [$z[1][0], $z[1][1], $z[1][3]]);
        self::assertLessThanOrEqual($z[1][2], $z[0][2]);
        self::assertSame([1], Hierarchical::cluster([[1.0]], 0.2));
        self::assertSame([], Hierarchical::cluster([], 0.2));
        $this->expectException(\InvalidArgumentException::class);
        Hierarchical::linkage([0.1], 2, 'centroid');
    }

    /** Topic embeddings: cats, markets, or other. */
    private static function embeddings(): Embeddings
    {
        return new Embeddings(new Config('ollama/test'), self::fake());
    }

    private static function fake(): Fake
    {
        $fake = new Fake(static function (HttpRequest $r): string {
            $data = [];
            foreach ((array) $r->json()['input'] as $i => $text) {
                $t = strtolower(Value::str($text));
                $v = [str_contains($t, 'cat') ? 1.0 : 0.02, str_contains($t, 'stock') ? 1.0 : 0.02, str_contains($t, 'weather') ? 1.0 : 0.02];
                $v[3] = strlen($t) % 7 / 100; // small jitter
                $data[] = ['index' => $i, 'embedding' => $v];
            }
            return (string) json_encode(['data' => $data]);
        });
        return $fake;
    }

    /**
     * @param list<array{index: int, tags: list<string>, content: string}> $blocks
     * @return array{index: int, tags: list<string>, content: string}
     */
    private static function block(array $blocks, string $needle): array
    {
        foreach ($blocks as $block) {
            if (str_contains($block['content'], $needle)) {
                return $block;
            }
        }
        self::fail("no block contains $needle");
    }

    private const string PAGE = "Cats sleep most of the day and a cat purrs when it is calm and happy.\n\n"
        . "Stock markets fell sharply today as stock traders sold shares in technology companies.\n\n"
        . "A cat grooms itself often; cats are clean animals that love warm sunny windows.\n\n"
        . "Analysts expect the stock index to recover once quarterly earnings reports arrive next week.\n\n"
        . "Short cat note.\n\n"
        . "The weather tomorrow brings rain.";

    public function testClustersLikeCrawl4ai(): void
    {
        $fake = self::fake();
        $blocks = (new CosineExtraction(new Embeddings(new Config('ollama/test'), $fake), wordCountThreshold: 10))->extractString(self::PAGE);
        self::assertCount(2, $blocks);
        self::assertSame(['index', 'tags', 'content'], array_keys($blocks[0]));
        foreach ($blocks as $block) {
            self::assertCount(3, $block['tags']);
        }
        $cat = self::block($blocks, 'Cats sleep');
        $stock = self::block($blocks, 'Stock markets');
        self::assertStringStartsWith('Cats sleep most of the day', $cat['content']);
        self::assertStringContainsString('warm sunny windows. Short cat note.', $cat['content']);
        self::assertStringContainsString('technology companies. Analysts expect', $stock['content']);
        self::assertContains('stock', $stock['tags']);
        // weather chunk is its own cluster, under the word threshold
        foreach ($blocks as $block) {
            self::assertStringNotContainsString('weather', $block['content']);
        }
        self::assertCount(1, $fake->requests);
    }

    public function testSemanticFilterAndRunWithSections(): void
    {
        $cosine = new CosineExtraction(self::embeddings(), semanticFilter: 'stock market news', wordCountThreshold: 5);
        // 6 chunks < 20: keep at most 3, the stock ones first (sim >= 0.3), topped up by similarity
        $kept = $cosine->filterDocuments(explode("\n\n", self::PAGE), 'stock market news');
        self::assertCount(3, $kept);
        self::assertStringStartsWith('Stock markets fell', $kept[0]);
        self::assertStringStartsWith('Analysts expect', $kept[1]);
        $blocks = $cosine->run('https://example.com', explode("\n\n", self::PAGE));
        self::assertNotSame([], $blocks);
        self::assertStringContainsString('Stock markets fell', $blocks[0]['content']);
    }

    public function testTagsAreDistinctiveTerms(): void
    {
        $tags = CosineExtraction::tags(['apple banana apple common', 'cherry cherry common date'], 2);
        self::assertSame([['apple', 'banana'], ['cherry', 'date']], $tags);
    }
}
