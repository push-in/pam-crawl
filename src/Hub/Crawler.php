<?php

declare(strict_types=1);

namespace Pam\Crawl\Hub;

/**
 * A named, ready-made crawler (crawl4ai BaseCrawler). Implementations take a URL plus
 * free-form options and return JSON-ready data; give the class #[AsCrawler('name')]
 * so the Hub can find it. They must be constructible without arguments.
 */
interface Crawler
{
    /**
     * @param array<string, mixed> $options crawler-specific settings
     * @return array<string, mixed>
     */
    public function run(string $url, array $options = []): array;
}
