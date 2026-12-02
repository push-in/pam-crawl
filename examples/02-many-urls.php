<?php

/**
 * 02 - Many URLs at once, streamed as they complete, with live crawl statistics.
 *
 * Run:      pam examples/02-many-urls.php
 * Expected: one line per page (status, time, words, title) in completion order,
 *           then a Stats summary (pages, ok/failed, pages/s, latency percentiles).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Stats;

$urls = [
    'https://example.com/',
    'https://books.toscrape.com/',
    'https://quotes.toscrape.com/',
    'https://httpbin.org/html',              // no <title>: falls back to the URL
    'https://httpbin.org/status/404',        // fails on purpose: shows up in Stats
    'https://en.wikipedia.org/wiki/PHP',
    'https://www.php.net/manual/en/introduction.php',
    'https://docs.python.org/3/tutorial/index.html',
];

$stats = new Stats();

$pages = Crawl::urls($urls)
    ->concurrency(8, perHost: 2)   // 8 requests in flight, at most 2 per host
    ->timeout(20)
    ->onPage($stats)               // Stats is a hook: it sees every page
    ->stream();                    // a Generator: pages arrive as they finish

foreach ($pages as $page) {
    $label = $page->ok ? ($page->meta->title ?: $page->url) : $page->url.' ('.$page->error.')';
    printf("%3d  %5.2fs  %6d words  %s\n", $page->status, $page->elapsed, $page->ok ? $page->wordCount : 0,
        mb_strimwidth($label, 0, 60, '...'));
}

echo "\n", $stats, "\n";
