<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Seed;

use Pam\Crawl\Frontier\Candidate;
use Pam\Crawl\Frontier\ContentRelevanceFilter;
use Pam\Crawl\Frontier\HeadCache;
use Pam\Crawl\Frontier\SeoFilter;
use Pam\Crawl\Seed\Head;
use PHPUnit\Framework\TestCase;

final class HeadFiltersTest extends TestCase
{
    public function testSeoFactorScores(): void
    {
        self::assertSame(1.0, SeoFilter::titleLength(str_repeat('a', 55)));
        self::assertSame(0.7, SeoFilter::titleLength(str_repeat('a', 45)));
        self::assertSame(0.7, SeoFilter::titleLength(str_repeat('a', 65)));
        self::assertSame(0.3, SeoFilter::titleLength('short'));
        self::assertSame(1.0, SeoFilter::metaDescription(str_repeat('d', 150)));
        self::assertSame(0.5, SeoFilter::metaDescription(str_repeat('d', 190)));
        self::assertSame(0.2, SeoFilter::metaDescription('tiny'));
        self::assertSame(0.5, SeoFilter::canonical(null, 'https://x.com/a'));
        self::assertSame(1.0, SeoFilter::canonical('/a', 'https://x.com/a'));
        self::assertSame(0.2, SeoFilter::canonical('https://x.com/b', 'https://x.com/a'));
        self::assertSame(1.0, SeoFilter::urlQuality('https://x.com/clean-path'));
        self::assertEqualsWithDelta(0.8 * 0.6 * 0.9, SeoFilter::urlQuality('https://x.com/2026/my_post?id=3'), 1e-12);
        self::assertEqualsWithDelta(0.6, (new SeoFilter(keywords: ['crawler', 'php']))->keywordPresence('A PHP crawler'), 1e-12);
        self::assertSame(0.0, (new SeoFilter())->keywordPresence('A PHP crawler'));
    }

    public function testSeoWeightedTotalAndAccepts(): void
    {
        $url = 'https://x.com/fast-php-crawler';
        $good = new Head(str_repeat('t', 55), meta: ['description' => str_repeat('d', 150)], links: ['canonical' => [['href' => $url]]], jsonld: [['@type' => 'Article']]);
        $filter = new SeoFilter(0.65, heads: $cache = new HeadCache());
        // 0.15 + 0 (no keywords) + 0.12 + 0.10 + 0.20 + 0.10 + 0.15
        self::assertEqualsWithDelta(0.82, $filter->score($url, $good), 1e-12);
        $noindex = new Head('t', meta: ['robots' => 'NOINDEX, follow']);
        self::assertEqualsWithDelta(0.15 * 0.3 + 0.12 * 0.2 + 0.10 * 0.5 + 0.15, $filter->score($url, $noindex), 1e-12);

        $cache->put($url, $good);
        $cache->put('https://x.com/bad', $noindex);
        $cache->put('https://x.com/down', false);
        self::assertTrue($filter->accepts(new Candidate($url, 1)));
        self::assertFalse($filter->accepts(new Candidate('https://x.com/bad', 1)));
        self::assertFalse($filter->accepts(new Candidate('https://x.com/down', 1)), 'unreachable URLs are rejected without refetching');
    }

    public function testContentRelevanceBm25(): void
    {
        $head = new Head('Async task cancellation', meta: ['description' => 'How to cancel asyncio tasks', 'keywords' => 'asyncio, timeout']);
        $filter = new ContentRelevanceFilter('task cancellation', 0.5, heads: $cache = new HeadCache());
        $doc = ContentRelevanceFilter::document($head);
        self::assertSame(3, substr_count($doc, 'Async task cancellation'));
        // task and cancel: 6 occurrences each in a 22-token document
        $perTerm = log(2 / 6.5 + 1) * (6 * 2.2) / (6 + 1.2 * (0.25 + 0.75 * 22 / 1000));
        self::assertEqualsWithDelta(2 * $perTerm, $filter->score($head), 1e-12);
        self::assertLessThan(0.5, $filter->score(new Head('Pricing')));

        $cache->put('https://x.com/a', $head);
        $cache->put('https://x.com/b', new Head('Pricing'));
        self::assertTrue($filter->accepts(new Candidate('https://x.com/a', 1)));
        self::assertFalse($filter->accepts(new Candidate('https://x.com/b', 1)));
    }

    public function testHeadCacheIsBounded(): void
    {
        $cache = new HeadCache(8);
        for ($i = 0; $i < 20; ++$i) {
            $cache->put('https://x.com/' . $i, new Head((string) $i));
        }
        self::assertLessThanOrEqual(8, $cache->count());
        self::assertInstanceOf(Head::class, $cache->peek('https://x.com/19'));
        self::assertNull($cache->peek('https://x.com/0'));
    }
}
