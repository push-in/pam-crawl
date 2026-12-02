<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Css;
use Pam\Crawl\Extract\Each;
use Pam\Crawl\Extract\Embedded;
use Pam\Crawl\Extract\Item;
use Pam\Crawl\Extract\JsonLd;
use Pam\Crawl\Extract\Money;
use Pam\Crawl\Extract\Number;
use Pam\Crawl\Extract\Regex;
use Pam\Crawl\Extract\XPath;
use PHPUnit\Framework\TestCase;

#[Item('.card')]
final readonly class CardFixture
{
    /** @param list<string> $tags */
    public function __construct(
        #[Css('h2')] public string $name,
        #[Css('.price'), Money] public int $cents,
        #[Css('a', attr: 'href')] public string $url,
        #[Css('.tag')] public array $tags = [],
        #[XPath('.//span[@class="sku"]'), Regex('/SKU-(\d+)/')] public ?int $sku = null,
    ) {
    }
}

final readonly class VariantFixture
{
    public function __construct(#[Css('b')] public string $color)
    {
    }
}

final readonly class ProductFixture
{
    /** @param list<VariantFixture> $variants */
    public function __construct(
        #[Css('h1'), JsonLd('name', type: 'Product')] public string $title,
        #[JsonLd('offers.price', type: 'Product')] public float $price,
        #[Embedded('..stock')] public int $stock,
        #[Css('li.v', all: true), Each(VariantFixture::class)] public array $variants,
        #[Css('.missing')] public string $fallback = 'n/a',
    ) {
    }
}

final readonly class RepeatedSelectorFixture
{
    public function __construct(
        #[Css('.missing'), Css('a', attr: 'title'), Css('a')] public string $title,
        #[XPath('//nope'), XPath('//a/@href')] public string $href,
    ) {
    }
}

final class ExtractTest extends TestCase
{
    public function testRepeatedSourcesOfTheSameKindFormAFallbackChain(): void
    {
        $item = Crawl::html('<a href="/x" title="Full title">Short</a>', 'https://shop.test/')->get()->extract(RepeatedSelectorFixture::class);
        self::assertNotNull($item);
        self::assertSame(['Full title', 'https://shop.test/x'], [$item->title, $item->href]);
    }

    public function testExtractAllWithClassLevelItemSelector(): void
    {
        $html = '<div class="card"><h2>Alpha</h2><span class="price">R$ 1.299,90</span><a href="/a">x</a><i class="tag">new</i><i class="tag">hot</i><span class="sku">SKU-42</span></div>'
            . '<div class="card"><h2>Beta</h2><span class="price">$5.50</span><a href="https://o.com/b">y</a></div>'
            . '<div class="card"><h2>Broken, no price</h2></div>';
        $items = Crawl::html($html, 'https://shop.test/list')->get()->extractAll(CardFixture::class);
        self::assertCount(2, $items);
        self::assertSame(['Alpha', 129990, 'https://shop.test/a', ['new', 'hot'], 42], [$items[0]->name, $items[0]->cents, $items[0]->url, $items[0]->tags, $items[0]->sku]);
        self::assertSame([550, [], null], [$items[1]->cents, $items[1]->tags, $items[1]->sku]);
    }

    public function testFallbackChainNestedListsAndDefaults(): void
    {
        $html = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"LD Name","offers":[{"@type":"Offer","price":"19.90"}]}</script>'
            . '<script id="__NEXT_DATA__" type="application/json">{"props":{"pageProps":{"product":{"stock":7}}}}</script>'
            . '<ul><li class="v"><b>red</b></li><li class="v"><b>blue</b></li></ul>';
        $p = Crawl::html($html, 'https://shop.test/p')->get()->extract(ProductFixture::class);
        self::assertNotNull($p);
        self::assertSame(['LD Name', 19.9, 7, 'n/a'], [$p->title, $p->price, $p->stock, $p->fallback]);
        self::assertSame(['red', 'blue'], array_map(static fn ($v) => $v->color, $p->variants));
    }

    public function testNumberParsingAcrossLocales(): void
    {
        foreach (['1.299,90' => 1299.9, '1,299.90' => 1299.9, '1.299' => 1299.0, '1,299' => 1299.0, '12,5' => 12.5, '3.14' => 3.14, '2k' => 2000.0, '1 234,5' => 1234.5, 'R$ -7,00' => -7.0] as $in => $out) {
            self::assertEqualsWithDelta($out, Number::parse($in), 0.0001, $in);
        }
    }
}
