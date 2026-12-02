<?php

declare(strict_types=1);

namespace Pam\Crawl;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Frontier\Filter;
use Pam\Crawl\Frontier\Plan;
use Pam\Crawl\Frontier\UrlFilter;

/**
 * Entry point.
 *
 *   $page = Crawl::url('https://example.com')->get();
 *   foreach (Crawl::urls($list)->concurrency(64)->stream() as $page) { ... }
 *   Crawl::site('https://docs.example.com')->depth(3)->only('/docs/*')->each(fn (Page $p) => ...);
 */
final class Crawl
{
    public static function url(string $url): Crawler
    {
        return new Crawler([$url]);
    }

    /** @param iterable<string|Request> $urls any iterable, consumed lazily */
    public static function urls(iterable $urls): Crawler
    {
        return new Crawler($urls);
    }

    /** Deep crawl from one or more seeds: same host, depth 3, 1000 pages, robots.txt respected. */
    public static function site(string ...$seeds): Crawler
    {
        return new Crawler(array_values($seeds), new Options(respectRobots: true), new Plan(filters: self::defaultFilters()));
    }

    /** Process HTML you already have (crawl4ai "raw:" URLs). */
    public static function html(string $html, string $baseUrl = 'about:blank'): Crawler
    {
        return new Crawler([new Request('raw:' . $html, meta: ['baseUrl' => $baseUrl])]);
    }

    /** @return list<UrlFilter> */
    public static function defaultFilters(): array
    {
        return [Filter::noAssets(), Filter::noNonsense()];
    }
}
