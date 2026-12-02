<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Dto;
use Pam\Crawl\Llm\LlmExtraction;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Dtos.php';

final class LlmExtractionTest extends TestCase
{
    public function testDtoSchemaDerivation(): void
    {
        $schema = Dto::schema(Offer::class);
        $this->assertSame('Offer', $schema['title']);
        $this->assertSame(['productName', 'priceCents', 'inStock'], $schema['required']);
        $this->assertSame(['type' => 'integer'], $schema['properties']['priceCents']);
        $this->assertSame('array', $schema['properties']['sellers']['type']);
        $this->assertSame('Seller', $schema['properties']['sellers']['items']['title']);
        $this->assertSame(['number', 'null'], $schema['properties']['mainSeller']['properties']['rating']['type']);
    }

    public function testSchemaModeWithDtoHydratesObjects(): void
    {
        $answer = "<blocks>[{\"product_name\": \"Mug\", \"price_cents\": \"1,250\", \"in_stock\": \"yes\", \"main_seller\": {\"name\": \"ACME\", \"rating\": \"4.5\"},"
            . " \"sellers\": [{\"name\": \"A\"}, {\"rating\": 1}]}, {\"product_name\": \"Broken\"}]</blocks>";
        $fake = new Fake([Fake::openai($answer, 100, 20)]);
        $x = new LlmExtraction(new Client(new Config('openai', 'k'), $fake), instruction: 'Get offers', schema: Offer::class);
        $offers = $x->extract(Fake::page(Fake::PRODUCTS));
        $this->assertCount(1, $offers, 'item missing required fields is dropped');
        $this->assertInstanceOf(Offer::class, $offers[0]);
        $this->assertSame(['Mug', 1250, true], [$offers[0]->productName, $offers[0]->priceCents, $offers[0]->inStock]);
        $this->assertSame(4.5, $offers[0]->mainSeller?->rating);
        $this->assertCount(1, $offers[0]->sellers);
        $this->assertSame(120, $x->usage->totalTokens);

        $prompt = $fake->requests[0]->json()['messages'][0]['content'];
        $this->assertStringContainsString('<url>https://shop.example.com/list</url>', $prompt);
        $this->assertStringContainsString('"priceCents"', $prompt, 'JSON schema embedded');
        $this->assertStringContainsString('Get offers', $prompt);
        $this->assertStringContainsString('Blue Mug', $prompt, 'page markdown sent');
    }

    public function testBlockModeChunksInParallelAndReportsErrors(): void
    {
        $fake = new Fake(static function ($req) {
            static $n = 0;
            return ++$n === 2 ? 'not json at all' : Fake::openai('<blocks>[{"index": 0, "tags": ["t"], "content": ["c' . $n . '"]}]</blocks>');
        });
        $x = new LlmExtraction(new Client(new Config('openai', 'k'), $fake), type: 'block', chunkTokenThreshold: 50, concurrency: 3);
        $text = implode("\n\n", array_map(static fn ($i) => str_repeat("word$i ", 30), range(1, 4)));
        $sections = $x->sections([$text]);
        $this->assertGreaterThan(2, count($sections));
        $blocks = $x->run('https://u.test', [$text]);
        $this->assertSame(count($sections), count($fake->requests));
        $this->assertSame(3, $fake->maxConcurrency);
        $errors = array_values(array_filter($blocks, static fn ($b) => $b['error'] === true));
        $this->assertCount(1, $errors);
        $this->assertSame(['error'], $errors[0]['tags']);
        $this->assertSame(['c1'], $blocks[0]['content']);
        $this->assertFalse($blocks[0]['error']);
        $this->assertStringContainsString('semantically relevant blocks', $fake->requests[0]->json()['messages'][0]['content']);
    }

    public function testForceJsonAndSalvage(): void
    {
        $x = new LlmExtraction(new Client(new Config('openai', 'k'), new Fake([])), schema: ['type' => 'object'], forceJson: true);
        $this->assertSame([['a' => 1, 'error' => false], ['a' => 2, 'error' => false]], $x->parse(new \Pam\Crawl\Llm\Completion('```json' . "\n" . '{"items": [{"a":1},{"a":2}]}' . "\n```", new \Pam\Crawl\Llm\TokenUsage())));
        $y = new LlmExtraction(new Client(new Config('openai', 'k'), new Fake([])));
        $out = $y->parse(new \Pam\Crawl\Llm\Completion('<blocks>[{"a":1}, {"b": bad}]</blocks>', new \Pam\Crawl\Llm\TokenUsage()));
        $this->assertSame(['a' => 1], $out[0]);
        $this->assertTrue($out[1]['error']);
        $this->assertStringContainsString('{"b": bad}', $out[1]['content']);
        $this->assertStringStartsWith("Here is the content from the URL:\n<url>u</url>\n\n<url_content>\nx\n", $y->prompt('u', 'x'), 'inferred-schema prompt when no schema');
    }
}
