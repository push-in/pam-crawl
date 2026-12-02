<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Seed;

use Pam\Crawl\Seed\DomainMapper;
use Pam\Crawl\Seed\Soft404;
use PHPUnit\Framework\TestCase;

final class DomainMapperTest extends TestCase
{
    public function testRobotsMining(): void
    {
        $parsed = DomainMapper::parseRobots("User-agent: *\nDisallow: /admin/\nDisallow: /*.pdf\nDisallow: /\nAllow: /public\nSitemap: https://x.com/s.xml\n");
        self::assertSame(['https://x.com/s.xml'], $parsed['sitemaps']);
        self::assertSame(['/admin/', '/public'], $parsed['paths']);
    }

    public function testFeedParsing(): void
    {
        $rss = '<?xml version="1.0"?><rss><channel><item><link>https://x.com/p1</link></item><item><link>/p2</link></item></channel></rss>';
        self::assertSame(['https://x.com/p1', 'https://x.com/p2'], DomainMapper::parseFeed($rss, 'https://x.com/feed'));
        $atom = '<feed xmlns="http://www.w3.org/2005/Atom"><entry><link href="https://x.com/a1"/></entry></feed>';
        self::assertSame(['https://x.com/a1'], DomainMapper::parseFeed($atom, 'https://x.com/atom.xml'));
        $guid = '<rss><channel><item><guid>https://x.com/g1</guid></item><item><guid isPermaLink="false">https://x.com/no</guid></item></channel></rss>';
        self::assertSame(['https://x.com/g1'], DomainMapper::parseFeed($guid, 'https://x.com/rss'));
        self::assertSame([], DomainMapper::parseFeed('not xml', 'https://x.com/'));
    }

    public function testCrtParsingToleratesTruncation(): void
    {
        $json = '[{"common_name":"x.com","name_value":"*.x.com\nwww.x.com\nevil.com"},{"common_name":"api.x.com","name_value":"API.x.com"},{"common_na';
        $hosts = DomainMapper::parseCrt($json, 'x.com');
        sort($hosts);
        self::assertSame(['api.x.com', 'www.x.com', 'x.com'], $hosts);
    }

    public function testDedupMergesSources(): void
    {
        $results = DomainMapper::dedup([
            ['https://X.com/a/', 'sitemap'],
            ['https://x.com/a', 'probe'],
            ['https://x.com/a?utm_source=z', 'feed'],
            ['/b', 'homepage'],
        ], 'x.com');
        self::assertCount(2, $results);
        self::assertSame('feed+probe+sitemap', $results[0]->source);
        self::assertSame('https://x.com/b', $results[1]->url);
    }

    public function testReducedNonsenseFilter(): void
    {
        self::assertTrue(DomainMapper::isNonsense('https://x.com/static/app.js'));
        self::assertTrue(DomainMapper::isNonsense('https://x.com/_next/data.json'));
        self::assertTrue(DomainMapper::isNonsense('https://x.com/a%0Ab'));
        self::assertFalse(DomainMapper::isNonsense('https://x.com/login'), 'mapper keeps login pages');
        self::assertFalse(DomainMapper::isNonsense('https://x.com/docs/start'));
    }

    public function testSoft404Fingerprint(): void
    {
        $page = '<html><head><title>Not here</title></head><body>Sorry</body></html>';
        $fp = Soft404::fromResponse(200, $page, '67');
        self::assertTrue($fp->relevant());
        self::assertTrue($fp->matches(200, $page));
        self::assertTrue($fp->matches(200, '<html><head><title>Not here</title></head><body>Other body</body></html>'));
        self::assertFalse($fp->matches(200, '<html><head><title>Docs</title></head></html>'));
        self::assertFalse($fp->matches(404, $page));
        self::assertFalse(Soft404::fromResponse(404, $page)->relevant());
    }

    public function testInvalidSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DomainMapper::for('x.com')->sources('sitemap+dns');
    }
}
