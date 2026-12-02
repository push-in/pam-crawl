<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Discover;

use Pam\Crawl\Crawl;
use Pam\Crawl\Discover\ApiDiscovery;
use PHPUnit\Framework\TestCase;

final class ApiDiscoveryTest extends TestCase
{
    public function testFrameworkDataRoutes(): void
    {
        $html = '<div id="__next"></div><script id="__NEXT_DATA__" type="application/json">{"buildId":"b123","page":"/blog/[slug]","props":{}}</script>'
            . '<link rel="https://api.w.org/" href="https://example.com/wp-json/">';
        $page = Crawl::html($html, 'https://example.com/blog/hello-world?ref=x')->get();
        $urls = array_map(static fn ($e) => $e->url, (new ApiDiscovery())->framework($page));
        self::assertContains('https://example.com/_next/data/b123/blog/hello-world.json?ref=x', $urls);
        self::assertContains('https://example.com/wp-json/wp/v2/posts?slug=hello-world', $urls);
    }

    public function testMinesSameSiteEndpointsAndSkipsNoise(): void
    {
        $js = 'fetch("/api/v2/products?page=1");axios.get(\'https://api.example.com/items\');'
            . 'const a="/static/app.js", b="https://www.google-analytics.com/collect", c=`/api/user/${id}`;'
            . 'gql("https://example.com/graphql");x="https:\/\/example.com\/api\/feed?x=1&y=2";';
        $found = [];
        foreach ((new ApiDiscovery())->mine($js, 'https://www.example.com/shop', 'bundle') as $e) {
            $found[$e->url] = $e->source;
        }
        self::assertSame('bundle', $found['https://www.example.com/api/v2/products?page=1'] ?? null);
        self::assertSame('bundle', $found['https://api.example.com/items'] ?? null);
        self::assertSame('graphql', $found['https://example.com/graphql'] ?? null);
        self::assertSame('bundle', $found['https://example.com/api/feed?x=1&y=2'] ?? null);
        self::assertCount(4, $found, implode(', ', array_keys($found)));
    }
}
