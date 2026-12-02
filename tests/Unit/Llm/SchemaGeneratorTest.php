<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\HtmlPreprocessor;
use Pam\Crawl\Llm\Learn;
use Pam\Crawl\Llm\SchemaGenerator;
use Pam\Crawl\Llm\Structure;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Dtos.php';

final class SchemaGeneratorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pam-crawl-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    private const string BAD = '{"name":"P","baseSelector":"div.product","fields":[{"name":"title","selector":"h2","type":"text"}]}';
    private const string HALF = '{"name":"P","baseSelector":"div.card","fields":[{"name":"title","selector":"h3","type":"text"},{"name":"price","selector":".price","type":"text"}]}';
    private const string GOOD = '```json
{"name":"P","baseSelector":"div.card","fields":[{"name":"title","selector":"h2.title","type":"text"},{"name":"price","selector":".price","type":"text"},{"name":"url","selector":"a.link","type":"attribute","attribute":"href"}]}
```';

    public function testRefinesUntilValidAndCaches(): void
    {
        $fake = new Fake([Fake::openai(self::BAD), Fake::openai(self::HALF), Fake::openai(self::GOOD)]);
        $gen = new SchemaGenerator(new Client(new Config('openai', 'k'), $fake), $this->dir);
        $page = Fake::page(Fake::PRODUCTS);
        $schema = $gen->generate($page, example: ['title' => 'Blue Mug', 'price' => '$12.50']);
        $this->assertSame('h2.title', $schema->fields[0]['selector']);
        $this->assertCount(3, $fake->requests);

        $messages = $fake->requests[1]->json()['messages'];
        $this->assertSame('assistant', $messages[1]['role']);
        $this->assertStringContainsString("**CRITICAL:** baseSelector `div.product` matched **0 elements**", $messages[2]['content']);
        $this->assertStringContainsString('<div.grid>', $messages[2]['content'], 'top-level structure shown');
        $last = $fake->requests[2]->json()['messages'][4]['content'];
        $this->assertStringContainsString('| title | 0/2 | *(empty)* |', $last);
        $this->assertStringContainsString('| price | 2/2 | $12.50 |', $last);
        $this->assertStringContainsString('Fields always empty: title', $last);

        $first = $fake->requests[0]->json()['messages'][0]['content'];
        $this->assertStringContainsString('## Example of target JSON object:', $first);
        $this->assertStringContainsString('HTML to analyze:', $first);
        $this->assertStringNotContainsString('<title>', substr($first, (int) strpos($first, 'HTML to analyze:')), '<head> dropped by the preprocessor');

        // cached: a same-layout page on the same domain needs no LLM call
        $other = Fake::page(str_replace(['Blue Mug', 'Red Pot'], ['Green Cup', 'Black Pan'], Fake::PRODUCTS), 'https://shop.example.com/page/2');
        $cached = (new SchemaGenerator(new Client(new Config('openai', 'k'), new Fake([])), $this->dir))
            ->generate($other, example: ['title' => 'Blue Mug', 'price' => '$12.50']);
        $this->assertSame('Green Cup', $cached->extract($other)[0]['title']);
    }

    public function testQueryOnlyInfersTargetFirst(): void
    {
        $fake = new Fake([Fake::openai('{"title": "Blue Mug", "url": "/p/blue-mug"}'), Fake::openai(self::GOOD)]);
        $schema = (new SchemaGenerator(new Client(new Config('openai', 'k'), $fake)))->generate(Fake::PRODUCTS, 'product titles and links');
        $this->assertSame('div.card', $schema->baseSelector);
        $this->assertStringContainsString('Extraction request: product titles and links', $fake->requests[0]->json()['messages'][0]['content']);
        $second = $fake->requests[1]->json()['messages'][0]['content'];
        $this->assertStringContainsString('## Query or explanation of target/goal data item:', $second);
        $this->assertStringContainsString('"url": "/p/blue-mug"', $second);
    }

    public function testValidateDiagnostics(): void
    {
        $vr = SchemaGenerator::validate(json_decode(self::HALF, true), Fake::PRODUCTS, 'CSS', ['title', 'price']);
        $this->assertFalse($vr['success']);
        $this->assertSame(3, $vr['base_elements_found']);
        $this->assertSame(1, $vr['populated_fields']);
        $this->assertSame(0.5, $vr['field_coverage']);
        $crash = SchemaGenerator::validate(['fields' => []], Fake::PRODUCTS);
        $this->assertStringStartsWith('Extraction crashed', $crash['issues'][0]);
    }

    public function testPreprocessorAndStructureHash(): void
    {
        $html = '<html><head><title>x</title><script>1</script></head><body><!-- c --><div class="a" style="color:red" data-k="v" onclick="x()">'
            . str_repeat('long ', 50) . '</div><div class="a" style="">' . str_repeat('long ', 50) . '</div><svg><path/></svg></body></html>';
        $out = HtmlPreprocessor::forSchema($html, 20);
        $this->assertStringNotContainsString('<head', $out);
        $this->assertStringNotContainsString('style=', $out);
        $this->assertStringNotContainsString('<svg', $out);
        $this->assertStringNotContainsString('<!--', $out);
        $this->assertStringContainsString('data-k="v"', $out);
        $this->assertSame(1, substr_count($out, 'class="a"'), 'duplicate dropped');
        $this->assertStringContainsString('>long long long long ...<', $out, 'crawl4ai truncation: strip()[:n] + "..."');

        $three = Fake::PRODUCTS;
        $one = preg_replace('#<div class="card" data-id="2">.*?</div>\s*</div>#s', '', Fake::PRODUCTS);
        $this->assertSame(Structure::hash($three), Structure::hash(str_replace('Blue', 'Navy', (string) $three)));
        $this->assertNotSame(Structure::hash($three), Structure::hash('<html><body><table><tr><td>x</td></tr></table></body></html>'));
        $this->assertSame(Structure::hash($three), Structure::hash((string) $one), 'item count does not change the layout hash');
    }

    public function testLearnOnceThenExtractWithoutLlm(): void
    {
        $llmSchema = '{"name":"P","baseSelector":"div.card","fields":[{"name":"title","selector":"h2","type":"text"},'
            . '{"name":"price","selector":".price","type":["text","regex"],"pattern":"([\\\\d.]+)"},{"name":"url","selector":"a","type":"attribute","attribute":"href"}]}';
        $fake = new Fake([Fake::openai($llmSchema)]);
        $client = new Client(new Config('openai', 'k'), $fake);
        $items = Learn::extract(Fake::page(Fake::PRODUCTS), LearnedProduct::class, $client, $this->dir);
        $this->assertCount(2, $items);
        $this->assertEquals(new LearnedProduct('Blue Mug', 12.5, '/p/blue-mug'), $items[0]);
        $this->assertCount(1, $fake->requests);
        $prompt = $fake->requests[0]->json()['messages'][0]['content'];
        $this->assertStringContainsString('- title (string, required)', $prompt);
        $this->assertStringContainsString('"price": 19.99', $prompt);

        // a second page with the same layout: no LLM at all (fresh client with an empty queue)
        $page2 = Fake::page(str_replace('Blue Mug', 'Teal Mug', Fake::PRODUCTS), 'https://shop.example.com/list?page=2');
        $again = Learn::extract($page2, LearnedProduct::class, new Client(new Config('openai', 'k'), new Fake([])), $this->dir);
        $this->assertSame('Teal Mug', $again[0]->title);
        $this->assertNotEmpty(glob($this->dir . '/learn-*.json'));
    }

    public function testLearnKeepsDeclaredSelectors(): void
    {
        $llmSchema = '{"name":"P","baseSelector":"div.grid > div","fields":[{"name":"title","selector":"h2","type":"text"},{"name":"price","selector":".wrong","type":"text"}]}';
        $fake = new Fake([Fake::openai($llmSchema)]);
        $items = Learn::extract(Fake::page(Fake::PRODUCTS), PartialProduct::class, new Client(new Config('openai', 'k'), $fake));
        $this->assertSame('$12.50', $items[0]->price, '#[Css(".price")] wins over the LLM');
        $schema = Learn::schema(Fake::page(Fake::PRODUCTS), PartialProduct::class, new Client(new Config('openai', 'k'), new Fake([])));
        $this->assertSame('div.card', $schema->baseSelector, '#[Item] wins');
        $this->assertStringContainsString('already known: selector ".price"', $fake->requests[0]->json()['messages'][0]['content']);
    }
}
