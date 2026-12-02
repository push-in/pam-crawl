<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Extract;

use Pam\Crawl\Extract\Extractor;
use Pam\Crawl\Extract\Schema;
use Pam\Crawl\Tests\Unit\Llm\Fake;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    private const array SCHEMA = [
        'name' => 'Products',
        'baseSelector' => 'div.card',
        'fields' => [
            ['name' => 'title', 'selector' => 'h2', 'type' => 'text', 'transform' => 'uppercase'],
            ['name' => 'price', 'selector' => '.price', 'type' => ['text', 'regex'], 'pattern' => '\$([\d.]+)'],
            ['name' => 'url', 'selector' => 'a.link', 'type' => 'attribute', 'attribute' => 'href'],
            ['name' => 'tags', 'selector' => 'ul.tags li', 'type' => 'list', 'fields' => [['name' => 'tag', 'type' => 'text']]],
            ['name' => 'seller', 'selector' => '.seller', 'type' => 'nested', 'fields' => [
                ['name' => 'name', 'selector' => '.name', 'type' => 'text'],
                ['name' => 'rating', 'selector' => '.rating', 'type' => 'text'],
            ]],
            ['name' => 'missing', 'selector' => '.nope', 'type' => 'text'],
            ['name' => 'stock', 'selector' => '.stock', 'type' => 'text', 'default' => 'unknown'],
        ],
    ];

    public function testCssSchemaParity(): void
    {
        $rows = Schema::fromArray(self::SCHEMA)->extract(Fake::page(Fake::PRODUCTS));
        $this->assertCount(2, $rows, 'empty third card is skipped');
        $this->assertSame([
            'title' => 'BLUE MUG',
            'price' => '12.50',
            'url' => '/p/blue-mug',
            'tags' => [['tag' => 'kitchen'], ['tag' => 'ceramic']],
            'seller' => ['name' => 'ACME', 'rating' => '4.5'],
            'stock' => 'unknown',
        ], $rows[0]);
        $this->assertArrayNotHasKey('missing', $rows[0]);
        $this->assertSame(['name' => 'PotCo'], $rows[1]['seller']);
    }

    public function testBaseFieldsComputedAndAbsoluteUrls(): void
    {
        $schema = Schema::fromArray(self::SCHEMA + ['baseFields' => [['name' => 'id', 'type' => 'attribute', 'attribute' => 'data-id']], 'absoluteUrls' => true]);
        $fields = $schema->fields;
        $fields[] = ['name' => 'label', 'type' => 'computed', 'function' => static fn (array $item) => ($item['title'] ?? '?') . ' @ ' . ($item['price'] ?? '?')];
        $fields[] = ['name' => 'evil', 'type' => 'computed', 'expression' => 'system("id")', 'default' => 'disabled'];
        $schema = new Schema($schema->name, $schema->baseSelector, $fields, $schema->baseFields, absoluteUrls: true);
        $rows = $schema->extract(Fake::page(Fake::PRODUCTS));
        $this->assertCount(3, $rows, 'card 3 has a base field, so it is kept');
        $this->assertSame('1', $rows[0]['id']);
        $this->assertSame('https://shop.example.com/p/blue-mug', $rows[0]['url']);
        $this->assertSame('BLUE MUG @ 12.50', $rows[0]['label']);
        $this->assertSame('disabled', $rows[0]['evil']);
        $this->assertSame(['id' => '3', 'tags' => [], 'stock' => 'unknown', 'label' => '? @ ?', 'evil' => 'disabled'], $rows[2]);
    }

    public function testXPathSchemaAndAutoDetection(): void
    {
        $schema = Schema::fromArray([
            'name' => 'X',
            'baseSelector' => "//div[@class='card']",
            'fields' => [
                ['name' => 'title', 'selector' => './/h2', 'type' => 'text'],
                ['name' => 'href', 'selector' => './/a/@href', 'type' => 'text'],
                ['name' => 'price', 'selector' => "span[contains(@class,'price')]", 'type' => 'text'],
                ['name' => 'tags', 'selector' => '.tags li', 'type' => 'nested_list', 'fields' => [['name' => 't', 'type' => 'text']]],
            ],
        ]);
        $this->assertTrue($schema->xpath);
        $rows = $schema->extract(Fake::PRODUCTS);
        $this->assertSame('Blue Mug', $rows[0]['title']);
        $this->assertSame('/p/blue-mug', $rows[0]['href']);
        $this->assertSame('$12.50', $rows[0]['price']);
        $this->assertSame([['t' => 'kitchen'], ['t' => 'ceramic']], $rows[0]['tags'], 'CSS selectors work inside an XPath schema');
    }

    public function testSiblingSourceAndRelativeCss(): void
    {
        $html = '<table><tr class="athing"><td class="t"><a href="/1">One</a></td></tr><tr><td class="subtext"><span class="score">10 points</span></td></tr>'
            . '<tr class="athing"><td class="t"><a href="/2">Two</a></td></tr><tr><td class="subtext"><span class="score">7 points</span></td></tr></table>';
        $rows = Schema::fromArray([
            'name' => 'HN',
            'baseSelector' => 'tr.athing',
            'fields' => [
                ['name' => 'title', 'selector' => '> td.t > a', 'type' => 'text'],
                ['name' => 'score', 'source' => '+ tr', 'selector' => '.score', 'type' => ['text', 'regex'], 'pattern' => '(\d+)'],
                ['name' => 'none', 'source' => '+ tr.nothing', 'selector' => '.score', 'type' => 'text'],
            ],
        ])->extract($html);
        $this->assertSame([['title' => 'One', 'score' => '10'], ['title' => 'Two', 'score' => '7']], $rows);
    }

    public function testHtmlTypeAndPipelines(): void
    {
        $rows = Schema::fromArray(['name' => 'h', 'baseSelector' => '.seller', 'fields' => [
            ['name' => 'html', 'selector' => '.name', 'type' => 'html'],
            ['name' => 'lower', 'selector' => '.name', 'type' => 'text', 'transform' => 'lowercase'],
            ['name' => 'self', 'type' => 'text'],
        ]])->extract(Fake::PRODUCTS);
        $this->assertSame('<span class="name">ACME</span>', $rows[0]['html']);
        $this->assertSame('acme', $rows[0]['lower']);
        $this->assertSame('ACME4.5', str_replace(' ', '', $rows[0]['self']));
    }

    public function testValidationAndRoundTrip(): void
    {
        $schema = Schema::fromJson((string) json_encode(self::SCHEMA));
        $this->assertSame(self::SCHEMA, $schema->toArray());
        $this->assertSame(self::SCHEMA, json_decode($schema->toJson(), true));
        $this->expectException(\InvalidArgumentException::class);
        Schema::fromArray(['baseSelector' => 'div', 'fields' => [['name' => 'x', 'type' => 'bogus']]]);
    }

    public function testInvalidFieldSelectorFallsBackToDefault(): void
    {
        $rows = Schema::fromArray(['name' => 'e', 'baseSelector' => '.card', 'fields' => [
            ['name' => 'ok', 'selector' => 'h2', 'type' => 'text'],
            ['name' => 'bad', 'selector' => 'h2[[[', 'type' => 'text', 'default' => 'd'],
        ]])->extract(Fake::PRODUCTS);
        $this->assertSame(['ok' => 'Blue Mug', 'bad' => 'd'], $rows[0]);
    }

    public function testToPhpClassProducesWorkingDto(): void
    {
        $schema = Schema::fromArray(self::SCHEMA);
        $suffix = 'G' . bin2hex(random_bytes(4));
        $php = $schema->toPhpClass("Pam\\Crawl\\Tests\\Generated\\Product$suffix");
        $this->assertStringContainsString('#[Item(\'div.card\')]', $php);
        $this->assertStringContainsString("#[Css('.price'), Regex('\\\\$([\\\\d.]+)')]", $php);
        $this->assertStringContainsString('Each(Product' . $suffix . 'Tags::class)', $php);
        $file = sys_get_temp_dir() . "/pam-schema-$suffix.php";
        file_put_contents($file, $php);
        try {
            require $file;
        } finally {
            unlink($file);
        }
        /** @var class-string $class */
        $class = "Pam\\Crawl\\Tests\\Generated\\Product$suffix";
        $items = Extractor::for($class)->all(Fake::page(Fake::PRODUCTS));
        $this->assertSame('BLUE MUG', $items[0]->title);
        $this->assertSame('12.50', $items[0]->price);
        $this->assertSame('https://shop.example.com/p/blue-mug', $items[0]->url);
        $this->assertSame('ACME', $items[0]->seller->name);
        $this->assertCount(2, $items[0]->tags);
        $this->assertSame('unknown', $items[0]->stock);
    }
}
