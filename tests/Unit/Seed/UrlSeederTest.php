<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Seed;

use Pam\Crawl\Seed\CommonCrawl;
use Pam\Crawl\Seed\Head;
use Pam\Crawl\Seed\Relevance;
use Pam\Crawl\Seed\SeedCache;
use Pam\Crawl\Seed\SeedStatus;
use Pam\Crawl\Seed\SeedUrl;
use Pam\Crawl\Seed\Sitemap;
use Pam\Crawl\Seed\UrlSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlSeederTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function nonsense(): iterable
    {
        yield 'robots' => ['https://x.com/robots.txt', true];
        yield 'nested sitemap' => ['https://x.com/sitemaps/sitemap-posts.xml.gz', true];
        yield 'well-known' => ['https://x.com/.well-known/security.txt', true];
        yield 'dot dir' => ['https://x.com/.git/config', true];
        yield 'wp-admin' => ['https://x.com/wp-admin/edit.php', true];
        yield 'login' => ['https://x.com/login?next=/', true];
        yield 'print' => ['https://x.com/post?print=1', true];
        yield 'tiny path' => ['https://x.com/ab', true];
        yield 'root' => ['https://x.com/', false];
        yield 'no path' => ['https://x.com', false];
        yield 'language root' => ['https://x.com/en', false];
        yield 'article' => ['https://x.com/blog/hello-world', false];
    }

    #[DataProvider('nonsense')]
    public function testNonsenseFilter(string $url, bool $expected): void
    {
        self::assertSame($expected, UrlSeeder::isNonsense($url));
    }

    public function testGlobMatchingIgnoresSchemeAndWww(): void
    {
        self::assertTrue(UrlSeeder::matches('https://www.x.com/blog/a', '*/blog/*'));
        self::assertTrue(UrlSeeder::matches('https://www.x.com/blog/a', 'x.com/blog/*'));
        self::assertTrue(UrlSeeder::matches('https://x.com/a', '*'));
        self::assertFalse(UrlSeeder::matches('https://x.com/docs/a', '*/blog/*'));
    }

    public function testUrlRelevanceMatchesCrawl4aiFormula(): void
    {
        // parts [example, com, blog]: exact 1.0, token 0.7, trigram jaccard 0.5 * 2/14
        $expected = (1.0 + 0.7 / 2 + (0.5 * 2 / 14) / 3) / (1 + 1 / 2 + 1 / 3);
        self::assertEqualsWithDelta($expected, Relevance::url('blog', 'https://example.com/blog'), 1e-9);
        self::assertSame(0.0, Relevance::url('zzz', 'https://ab.io/'));
    }

    public function testBm25IsMinMaxNormalized(): void
    {
        $scores = Relevance::bm25('team pricing', ['Pricing plans for teams', 'About the company', 'Blog', 'Careers', 'Plans and prices']);
        self::assertSame(1.0, $scores[0]);
        self::assertSame(0.0, $scores[1]);
        self::assertGreaterThan(0.0, $scores[4]);
        self::assertLessThan(1.0, $scores[4]);
        // 3 docs where every query term sits in 2 of them: BM25Okapi is flat, Lucene IDF re-ranks
        $small = Relevance::bm25('pricing plans', ['Pricing plans for teams', 'About the company', 'Plans and prices']);
        self::assertSame(0.0, $small[1]);
        self::assertGreaterThan(0.5, $small[2]);
        self::assertSame([0.5, 0.5], Relevance::bm25('pricing', ['pricing', 'pricing']));
        self::assertSame([0.0, 0.0], Relevance::bm25('', ['a', 'b']));
    }

    public function testScoreUsesHeadsThenUrlFallback(): void
    {
        $results = [
            new SeedUrl('https://x.com/pricing', SeedStatus::Valid, new Head('Pricing plans', meta: ['description' => 'pricing for teams'])),
            new SeedUrl('https://x.com/about', SeedStatus::Valid, new Head('About us')),
            new SeedUrl('https://x.com/pricing-old', SeedStatus::Valid, new Head()),
            new SeedUrl('https://x.com/dead', SeedStatus::NotValid),
        ];
        $scored = UrlSeeder::score($results, 'pricing');
        self::assertSame(1.0, $scored[0]->score);
        self::assertSame(0.0, $scored[1]->score);
        self::assertEqualsWithDelta(Relevance::url('pricing', 'https://x.com/pricing-old'), $scored[2]->score, 1e-12);
        self::assertNull($scored[3]->score);
        // without heads every URL gets the URL-string score
        $noHeads = UrlSeeder::score([new SeedUrl('https://x.com/pricing')], 'pricing', useHeads: false);
        self::assertGreaterThan(0.5, $noHeads[0]->score);
    }

    public function testListModeDedupsAndFiltersWithoutNetwork(): void
    {
        $seeds = UrlSeeder::list(['https://x.com/blog/a', 'https://x.com/blog/a', 'https://x.com/login', 'https://x.com/docs/b'])
            ->extractHead(false)->pattern('*/blog/*')->cache(false)->urls();
        self::assertCount(1, $seeds);
        self::assertSame(SeedStatus::Unknown, $seeds[0]->status);
        self::assertSame('list', $seeds[0]->source);

        $ranked = UrlSeeder::list(['https://x.com/about-us', 'https://x.com/pricing-plans'])->extractHead(false)->query('pricing')->cache(false)->urls();
        self::assertSame('https://x.com/pricing-plans', $ranked[0]->url, 'URL-only relevance fallback ranks without heads');
    }

    public function testInvalidSourceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UrlSeeder::for('x.com')->sources('sitemap+ftp');
    }

    public function testSeedUrlRoundTrip(): void
    {
        $seed = new SeedUrl('https://x.com/a', SeedStatus::Valid, new Head('A'), 0.5, 'sitemap', 'http://x.com/a');
        self::assertEquals($seed, SeedUrl::fromArray(json_decode(json_encode($seed), true)));
    }

    public function testSitemapParsing(): void
    {
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc> https://x.com/a </loc><lastmod>2026-01-02</lastmod></url>'
            . '<url><loc>https://x.com/b</loc><lastmod>2026-03-04</lastmod></url></urlset>';
        $rows = iterator_to_array(Sitemap::parse($xml), false);
        self::assertSame([['url', 'https://x.com/a', '2026-01-02'], ['url', 'https://x.com/b', '2026-03-04']], $rows);
        self::assertSame('2026-03-04', Sitemap::latestLastmod($xml));

        $index = '<sitemapindex><sitemap><loc>https://x.com/s1.xml</loc></sitemap></sitemapindex>';
        self::assertSame([['sitemap', 'https://x.com/s1.xml', null]], iterator_to_array(Sitemap::parse($index), false));

        $text = "https://x.com/one\n\nnot a url\nhttps://x.com/two\n";
        self::assertSame(['https://x.com/one', 'https://x.com/two'], array_column(iterator_to_array(Sitemap::parse($text), false), 1));
        self::assertSame(['https://x.com/s.xml'], Sitemap::fromRobots("User-agent: *\nSitemap: https://x.com/s.xml\nsitemap:https://x.com/s.xml"));
    }

    public function testCommonCrawlRecords(): void
    {
        self::assertSame('https://x.com/a', CommonCrawl::parseRecord('{"urlkey":"com,x)/a","url":"https://x.com/a","status":"200"}'));
        self::assertNull(CommonCrawl::parseRecord('garbage'));
    }

    public function testCacheRoundTripAndAtomicLists(): void
    {
        $dir = sys_get_temp_dir() . '/pam-seed-' . bin2hex(random_bytes(4));
        $cache = new SeedCache($dir, 60.0);
        try {
            self::assertNull($cache->get('head', 'https://x.com'));
            $cache->put('head', 'https://x.com', ['url' => 'https://x.com', 'status' => 'valid']);
            self::assertSame('valid', $cache->get('head', 'https://x.com')['status']);
            self::assertNull($cache->get('head', 'https://x.com', ttl: -1.0), 'stale entries are ignored');

            $writer = $cache->writer('sitemap', 'x.com');
            $writer->write('https://x.com/a');
            self::assertNull($cache->lines('sitemap', 'x.com'), 'nothing visible before commit');
            $writer->commit();
            self::assertSame(['https://x.com/a'], iterator_to_array($cache->lines('sitemap', 'x.com'), false));

            $aborted = $cache->writer('sitemap', 'y.com');
            $aborted->write('https://y.com/a');
            unset($aborted);
            self::assertNull($cache->lines('sitemap', 'y.com'), 'abandoned lists are discarded');
            self::assertNull((new SeedCache(null))->get('head', 'x'));
        } finally {
            self::remove($dir);
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
