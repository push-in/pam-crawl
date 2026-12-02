<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Crawl;
use Pam\Crawl\Embedded\Devalue;
use Pam\Crawl\Embedded\Scanner;
use PHPUnit\Framework\TestCase;

final class ContentTest extends TestCase
{
    private const string ARTICLE = <<<'HTML'
        <html><head><title>T</title><meta name="description" content="Desc"></head><body>
        <header class="site-header"><nav><a href="/">Home</a> <a href="/blog">Blog</a> <a href="/about">About</a></nav></header>
        <div class="sidebar"><ul><li><a href="/x1">Popular one</a></li><li><a href="/x2">Popular two</a></li><li><a href="/x3">Popular three</a></li></ul></div>
        <article class="post"><h1>Crawling politely</h1>
        <p>Polite crawlers respect robots.txt, keep a crawl delay per host, and back off when servers answer 429 or 503, which keeps everyone happy.</p>
        <p>They also cache responses, revalidate with ETag and Last-Modified, and avoid fetching the same URL twice, saving bandwidth for both sides.</p>
        <div class="share">Share on <a href="https://x.com">X</a> <a href="https://fb.com">Facebook</a></div>
        </article>
        <footer>© 2026 Example · <a href="/terms">Terms</a></footer></body></html>
        HTML;

    public function testMainContentDropsBoilerplate(): void
    {
        $fit = Crawl::html(self::ARTICLE, 'https://ex.com/post')->get()->content->raw;
        self::assertStringStartsWith('# Crawling politely', $fit);
        self::assertStringContainsString('back off when servers answer 429', $fit);
        foreach (['Popular one', 'Share on', 'Terms', 'About'] as $noise) {
            self::assertStringNotContainsString($noise, $fit);
        }
    }

    public function testBm25FocusKeepsRelevantParagraph(): void
    {
        $md = Crawl::html(self::ARTICLE, 'https://ex.com/post')->get()->markdown(focus: 'etag revalidate cache');
        self::assertStringContainsString('revalidate with ETag', $md);
        self::assertStringNotContainsString('crawl delay per host', $md);
    }

    public function testMetaLinksAndTables(): void
    {
        $page = Crawl::html(self::ARTICLE . '<table><caption>Plans</caption><thead><tr><th>Plan</th><th>Price</th></tr></thead><tbody><tr><td rowspan="2">Pro</td><td>10</td></tr><tr><td>20</td></tr></tbody></table>', 'https://ex.com/post')->get();
        self::assertSame(['T', 'Desc'], [$page->meta->title, $page->meta->description]);
        self::assertContains('https://ex.com/blog', $page->links->urls(true));
        self::assertContains('https://x.com', array_map(static fn ($l) => rtrim($l->url, '/'), $page->links->external));
        $table = $page->tables[0] ?? null;
        self::assertNotNull($table);
        self::assertSame(['Plan', 'Price'], $table->headers);
        self::assertSame([['Pro', '10'], ['Pro', '20']], $table->rows);
    }

    public function testHydrationSources(): void
    {
        $html = '<script>window.__INITIAL_STATE__ = {user: {name: \'Ana\', tags: [1,2,],}, ok: true};</script>'
            . '<script type="application/json" id="__NUXT_DATA__">[{"data":1},{"title":2},"Hello"]</script>'
            . '<script>self.__next_f.push([1,"1:{\"a\":\"b\"}\n"])</script>';
        $data = Crawl::html($html, 'https://ex.com/')->get()->embedded;
        self::assertSame('Ana', $data['INITIAL_STATE']['user']['name'] ?? null);
        self::assertSame(['data' => ['title' => 'Hello']], $data['nuxt']);
        self::assertSame(['a' => 'b'], $data['nextFlight']['rows']['1'] ?? null);
    }

    public function testScannerAndDevalueEdgeCases(): void
    {
        self::assertSame('{"a":"}"}', Scanner::balanced('x={"a":"}"};', 2));
        self::assertSame(['k' => 'v', 'n' => null], json_decode(Scanner::relaxJson("{k: 'v', n: undefined,}"), true));
        self::assertSame(['x' => [null, 'b']], Devalue::revive([['x' => 1], [-1, 2], 'b']));
    }
}
