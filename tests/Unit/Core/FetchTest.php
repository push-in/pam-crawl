<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Fetch\Buffer;
use Pam\Crawl\Fetch\Robots;
use Pam\Crawl\Fetch\UserAgent;
use PHPUnit\Framework\TestCase;

final class FetchTest extends TestCase
{
    public function testRobotsLongestMatchWildcardsAndDelay(): void
    {
        $robots = new Robots('Mozilla/5.0');
        $robots->load('ex.com', "User-agent: *\nDisallow: /private/\nAllow: /private/ok\nDisallow: /*.pdf\$\nCrawl-delay: 2\nSitemap: https://ex.com/s.xml", 200);
        self::assertTrue($robots->allowed('ex.com', 'https://ex.com/public'));
        self::assertFalse($robots->allowed('ex.com', 'https://ex.com/private/x'));
        self::assertTrue($robots->allowed('ex.com', 'https://ex.com/private/ok/1'));
        self::assertFalse($robots->allowed('ex.com', 'https://ex.com/f/a.pdf'));
        self::assertTrue($robots->allowed('ex.com', 'https://ex.com/f/a.pdf?x=1'));
        self::assertSame(2.0, $robots->crawlDelay('ex.com'));
        self::assertSame(['https://ex.com/s.xml'], $robots->sitemaps('ex.com'));
    }

    public function testRobotsSpecificAgentGroupWins(): void
    {
        $robots = new Robots('PamCrawl/1.0');
        $robots->load('ex.com', "User-agent: *\nDisallow: /\n\nUser-agent: pamcrawl\nDisallow: /admin", 200);
        self::assertTrue($robots->allowed('ex.com', 'https://ex.com/page'));
        self::assertFalse($robots->allowed('ex.com', 'https://ex.com/admin'));
    }

    public function testDownloadFilenames(): void
    {
        self::assertSame('report final.pdf', Buffer::filename("attachment; filename*=UTF-8''report%20final.pdf", 'https://x/y', 'application/pdf'));
        self::assertSame('a.zip', Buffer::filename('attachment; filename="a.zip"', 'https://x/y', ''));
        self::assertSame('file.csv', Buffer::filename('', 'https://x/dl/file.csv?x=1', 'text/csv'));
        self::assertMatchesRegularExpression('/^download_[0-9a-f]{10}\.pdf$/', Buffer::filename('', 'https://x/', 'application/pdf'));
    }

    public function testClientHintsMatchUserAgent(): void
    {
        $hints = UserAgent::clientHints('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36');
        self::assertStringContainsString('"Google Chrome";v="142"', $hints['sec-ch-ua']);
        self::assertSame('"Windows"', $hints['sec-ch-ua-platform']);
        self::assertSame([], UserAgent::clientHints('Mozilla/5.0 (X11; Linux x86_64; rv:145.0) Gecko/20100101 Firefox/145.0'));
    }
}
