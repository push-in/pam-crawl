<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Llm\HttpRequest;
use Pam\Crawl\Llm\HttpResponse;
use Pam\Crawl\Llm\LlmException;
use Pam\Crawl\Llm\Value;
use PHPUnit\Framework\TestCase;

final class EmbeddingsTest extends TestCase
{
    /**
     * Deterministic 8-dim bag-of-words vector.
     *
     * @return list<float>
     */
    public static function vector(string $text): array
    {
        $counts = array_fill(0, 8, 0);
        foreach (preg_split('/\W+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            ++$counts[crc32($word) % 8];
        }
        return array_map(static fn (int $c): float => (float) $c, array_values($counts));
    }

    /** OpenAI-compatible fake: /embeddings answers with shuffled indexes, records requests. */
    public static function openAiFake(): Fake
    {
        return new Fake(static function (HttpRequest $r): string {
            $body = $r->json();
            $data = [];
            foreach ((array) $body['input'] as $i => $text) {
                $data[] = ['object' => 'embedding', 'index' => $i, 'embedding' => self::vector(Value::str($text))];
            }
            return (string) json_encode(['object' => 'list', 'data' => array_reverse($data), 'model' => $body['model'], 'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3]]);
        });
    }

    public function testOpenAiCompatibleRequestBatchingOrderAndCache(): void
    {
        $fake = self::openAiFake();
        $emb = new Embeddings(new Config('ollama/nomic-embed-text'), $fake, batchSize: 2);
        $texts = ['alpha beta', 'gamma', 'alpha beta', 'delta', 'epsilon zeta'];
        $vectors = $emb->embedMany($texts);
        self::assertCount(5, $vectors);
        foreach ($texts as $i => $text) {
            self::assertSame(self::vector($text), $vectors[$i]);
        }
        // 4 unique texts, 2 per request
        self::assertCount(2, $fake->requests);
        $first = $fake->requests[0];
        self::assertSame('http://localhost:11434/v1/embeddings', $first->url);
        self::assertSame(['model' => 'nomic-embed-text', 'input' => ['alpha beta', 'gamma']], $first->json());
        self::assertArrayNotHasKey('Authorization', $first->headers);
        self::assertSame(6, $emb->usage->promptTokens);

        // cached: no new request
        self::assertSame(self::vector('gamma'), $emb->embed('gamma'));
        self::assertCount(2, $fake->requests);
        self::assertSame(4, $emb->cached());
    }

    public function testLruEvictsOldest(): void
    {
        $fake = self::openAiFake();
        $emb = new Embeddings(new Config('ollama/x'), $fake, cacheSize: 2);
        $emb->embed('a');
        $emb->embed('b');
        $emb->embed('a'); // refresh a
        $emb->embed('c'); // evicts b
        self::assertCount(3, $fake->requests);
        $emb->embed('a');
        self::assertCount(3, $fake->requests);
        $emb->embed('b');
        self::assertCount(4, $fake->requests);
    }

    public function testGeminiBatchEmbedContents(): void
    {
        $fake = new Fake(static function (HttpRequest $r): string {
            $out = [];
            foreach (Value::arr($r->json()['requests'] ?? []) as $req) {
                $out[] = ['values' => self::vector(Value::str(Value::at($req, 'content', 'parts', 0, 'text')))];
            }
            return (string) json_encode(['embeddings' => $out]);
        });
        $emb = new Embeddings(new Config('gemini', apiToken: 'g-key'), $fake, dimensions: 8);
        self::assertSame('text-embedding-004', $emb->model);
        $vectors = $emb->embedMany(['one', 'two']);
        self::assertSame([self::vector('one'), self::vector('two')], $vectors);
        $req = $fake->requests[0];
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:batchEmbedContents', $req->url);
        self::assertSame('g-key', $req->headers['x-goog-api-key']);
        self::assertSame(['model' => 'models/text-embedding-004', 'content' => ['parts' => [['text' => 'one']]], 'outputDimensionality' => 8], Value::at($req->json(), 'requests', 0));
    }

    public function testOpenAiDefaultModelTokenAndDimensions(): void
    {
        $fake = self::openAiFake();
        $emb = new Embeddings(new Config('openai', apiToken: 'sk-test'), $fake, dimensions: 256);
        $emb->embed('hello');
        $req = $fake->requests[0];
        self::assertSame('https://api.openai.com/v1/embeddings', $req->url);
        self::assertSame('Bearer sk-test', $req->headers['Authorization']);
        self::assertSame(['model' => 'text-embedding-3-small', 'input' => ['hello'], 'dimensions' => 256], $req->json());
    }

    public function testRetriesThenFailsClearly(): void
    {
        $calls = 0;
        $fake = new Fake(static function (HttpRequest $r) use (&$calls): HttpResponse {
            ++$calls;
            return $calls === 1
                ? new HttpResponse(503, '{"error":{"message":"busy"}}')
                : new HttpResponse(200, (string) json_encode(['data' => [['index' => 0, 'embedding' => [1, 0]]]]));
        });
        $emb = new Embeddings(new Config('ollama/x', backoffBaseDelay: 0.0), $fake);
        self::assertSame([1.0, 0.0], $emb->embed('x'));
        self::assertSame(2, $calls);

        $bad = new Embeddings(new Config('ollama/x', backoffBaseDelay: 0.0, backoffMaxAttempts: 1), new Fake([new HttpResponse(400, '{"error":{"message":"model not found"}}')]));
        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('Embeddings HTTP 400: model not found');
        $bad->embed('x');
    }

    public function testVectorCountMismatchAndAnthropic(): void
    {
        $emb = new Embeddings(new Config('ollama/x'), new Fake([(string) json_encode(['data' => []])]));
        try {
            $emb->embed('x');
            self::fail('expected exception');
        } catch (LlmException $e) {
            self::assertStringContainsString('0 vectors for 1 inputs', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        new Embeddings(new Config('anthropic', apiToken: 'k'));
    }

    public function testCosineHelpers(): void
    {
        self::assertEqualsWithDelta(1.0, Embeddings::cosine([1, 2, 3], [2, 4, 6]), 1e-12);
        self::assertEqualsWithDelta(0.0, Embeddings::cosine([1, 0], [0, 1]), 1e-12);
        self::assertEqualsWithDelta(-1.0, Embeddings::cosine([1, 0], [-3, 0]), 1e-12);
        self::assertSame(0.0, Embeddings::cosine([0, 0], [1, 1]));
        $n = Embeddings::normalize([3, 4]);
        self::assertEqualsWithDelta(0.6, $n[0], 1e-9);
        self::assertEqualsWithDelta(1.0, Embeddings::dot($n, $n), 1e-9);
    }
}
