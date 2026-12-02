<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Ask;
use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\LlmContentFilter;
use Pam\Crawl\Llm\LlmTableExtraction;
use Pam\Crawl\Llm\MarkdownHtml;
use PHPUnit\Framework\TestCase;

final class LlmFeaturesTest extends TestCase
{
    public function testContentFilterRoundTripsMarkdownThroughPage(): void
    {
        $md = "# Blue Mug\n\nA **ceramic** mug, see [details](https://shop.example.com/p/blue-mug).\n\n- dishwasher safe\n- 350 ml\n\n| Size | Price |\n| --- | --- |\n| M | 12.50 |";
        $fake = new Fake([Fake::openai("Sure!\n<content>\n$md\n</content>")]);
        $filter = new LlmContentFilter(new Client(new Config('openai', 'k'), $fake), 'Only the product', ignoreCache: true);
        $out = Fake::page(Fake::PRODUCTS)->markdown(filter: $filter);
        $this->assertStringContainsString('# Blue Mug', $out);
        $this->assertStringContainsString('**ceramic**', $out);
        $this->assertStringContainsString('[details](https://shop.example.com/p/blue-mug)', $out);
        $this->assertMatchesRegularExpression('/^[-*] dishwasher safe$/m', $out);
        $this->assertStringContainsString('| M | 12.50 |', $out);
        $prompt = $fake->requests[0]->json()['messages'][0]['content'];
        $this->assertStringContainsString('Only the product', $prompt);
        $this->assertStringContainsString('class=\\\\\\"card\\\\\\"', $prompt, 'crawl4ai sanitize_html + escape_json_string');
    }

    public function testContentFilterCachesByMd5(): void
    {
        $dir = sys_get_temp_dir() . '/pam-crawl-cf-' . bin2hex(random_bytes(4));
        $fake = new Fake([Fake::openai('<content>cached once</content>')]);
        $make = static fn (Fake $f) => new LlmContentFilter(new Client(new Config('openai', 'k'), $f), 'x' . $dir, cacheDir: $dir);
        $this->assertSame(['cached once'], $make($fake)->filterContent('<p>hello</p>'));
        $this->assertSame(['cached once'], $make(new Fake([]))->filterContent('<p>hello</p>'));
        $this->assertCount(1, glob("$dir/*.json") ?: []);
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);
    }

    public function testMarkdownHtmlRenderer(): void
    {
        $html = MarkdownHtml::render("## T\n\n```php\necho '<b>';\n```\n\n> quote\n\n1. one\n2. two\n   - nested\n\n---\n\nline `code` *em* ![i](/x.png)");
        $this->assertStringContainsString('<h2>T</h2>', $html);
        $this->assertStringContainsString('<pre><code class="language-php">echo &apos;&lt;b&gt;&apos;;</code></pre>', $html);
        $this->assertStringContainsString('<blockquote><p>quote</p>', $html);
        $this->assertStringContainsString('<ol><li>one</li><li>two<ul><li>nested</li></ul>', $html);
        $this->assertStringContainsString('<hr>', $html);
        $this->assertStringContainsString('<code>code</code> <em>em</em> <img src="/x.png" alt="i">', $html);
    }

    public function testTableExtractionWholeAndChunked(): void
    {
        $answer = '{"tables": [{"headers": [["Name", "Qty"]], "rows": [[["a", "1"]], ["b"]], "caption": "Stock"}]}';
        $fake = new Fake([Fake::openai('not json'), Fake::openai($answer)]);
        $tables = (new LlmTableExtraction(new Client(new Config('openai', 'k'), $fake)))->extract('<table><tr><th>Name</th><th>Qty</th></tr><tr><td>a</td><td>1</td></tr></table>');
        $this->assertCount(2, $fake->requests, 'invalid answer retried (maxTries)');
        $this->assertSame(['Name', 'Qty'], $tables[0]['headers']);
        $this->assertSame([['a', '1'], ['b', '']], $tables[0]['rows'], 'flattened and padded');
        $this->assertSame(['row_count' => 2, 'column_count' => 2, 'has_headers' => true], $tables[0]['metadata']);
        $this->assertStringContainsString('MAKE SURE TO EXTRACT ALL DATA', $fake->requests[1]->json()['messages'][0]['content']);
        $this->assertSame([], (new LlmTableExtraction(new Client(new Config('openai', 'k'), new Fake([]))))->extract('<p>no tables</p>'));

        $rows = implode('', array_map(static fn ($i) => "<tr><td>item $i</td><td>$i</td></tr>", range(1, 60)));
        $big = "<table><thead><tr><th>Item</th><th>N</th></tr></thead><tbody>$rows</tbody></table>";
        $fake = new Fake(static function ($req) {
            preg_match_all('/item (\d+)/', $req->body, $m);
            return Fake::openai((string) json_encode([['headers' => ['Item', 'N'], 'rows' => array_map(static fn ($n) => ["item $n", $n], $m[1])]]));
        });
        $x = new LlmTableExtraction(new Client(new Config('openai', 'k'), $fake), chunkTokenThreshold: 300, minRowsPerChunk: 5, maxParallelChunks: 3);
        $tables = $x->extract($big);
        $this->assertGreaterThan(1, count($fake->requests));
        $this->assertSame(3, $fake->maxConcurrency);
        $this->assertCount(1, $tables);
        $this->assertCount(60, $tables[0]['rows']);
        $this->assertSame('item 60', $tables[0]['rows'][59][0]);
        $this->assertTrue($tables[0]['metadata']['chunked']);
        $this->assertStringContainsString('<th>Item</th>', $fake->requests[1]->body, 'header repeated in every chunk');
        $this->assertStringContainsString('This is part 2 of', $fake->requests[1]->body);
    }

    public function testAskUsesBm25ContextAndParsesCitations(): void
    {
        $doc = "# Store policies\n\nShipping takes 3 to 5 business days within Brazil.\n\n"
            . "Refunds are accepted within 30 days of delivery if the item is unused.\n\n"
            . "Our office is open Monday to Friday.\n\nWe are hiring engineers and designers.\n\n"
            . "Subscribe to the newsletter for weekly deals.\n\nOrders above 200 ship for free.\n\n"
            . "Gift cards never expire and cannot be refunded.";
        $fake = new Fake(static function ($req) {
            $prompt = $req->json()['messages'][1]['content'];
            preg_match('/⟨(\d)⟩ Refunds/u', $prompt, $r);
            preg_match('/⟨(\d)⟩ Gift/u', $prompt, $g);
            return Fake::openai("Refunds within 30 days ⟨{$r[1]}⟩; gift cards are not refundable ⟨{$g[1]}⟩ ⟨9⟩.");
        });
        $ask = new Ask(new Client(new Config('openai', 'k'), $fake), topK: 3, passageWords: 5);
        $answer = $ask->ask($doc, 'Can I get a refund, and are gift cards refundable?');
        $this->assertCount(3, $answer->context);
        $this->assertCount(2, $answer->citations, 'unknown ⟨9⟩ ignored');
        $this->assertStringStartsWith('Refunds are accepted', $answer->citations[0]['text']);
        $this->assertStringStartsWith('Gift cards', $answer->citations[1]['text']);
        $this->assertLessThan($answer->citations[1]['n'], $answer->citations[0]['n'], 'context kept in document order');
        $messages = $fake->requests[0]->json()['messages'];
        $this->assertSame('system', $messages[0]['role']);
        $this->assertStringEndsWith('Question: Can I get a refund, and are gift cards refundable?', $messages[1]['content']);
        $this->assertSame(15, $ask->usage->totalTokens);
    }
}
