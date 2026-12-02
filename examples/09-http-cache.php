<?php

/**
 * 09 - Persistent HTTP cache (SQLite) with conditional revalidation (ETag/Last-Modified).
 *
 * Run:      pam examples/09-http-cache.php
 * Expected: three passes over the same URLs: network (from_cache = no), cache
 *           (from_cache = yes, near-zero time), then expired entries revalidated
 *           with conditional requests (304s are served from the cache).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Crawl;
use Pam\Crawl\Stats;

$db = sys_get_temp_dir().'/pam-crawl-example-09.sqlite';
array_map(unlink(...), glob($db.'*') ?: []);   // start from an empty cache

$urls = ['https://example.com/', 'https://www.rfc-editor.org/rfc/rfc9309.html', 'https://docs.python.org/3/library/json.html'];

$pass = static function (string $label, \Pam\Crawl\Crawler $crawler): void {
    $stats = new Stats();
    foreach ($crawler->onPage($stats)->stream() as $page) {
        printf("  %-46s %3d  from_cache=%-3s %6.3fs\n", $page->url, $page->status, $page->fromCache ? 'yes' : 'no', $page->elapsed);
    }
    printf("  %s: %s\n\n", $label, $stats);
};

echo "1) first run: everything comes from the network\n";
$pass('network', Crawl::urls($urls)->cache($db));

echo "2) second run: fresh entries are served from SQLite\n";
$pass('cached', Crawl::urls($urls)->cache($db));

echo "3) ttl = 0: entries are stale, so they are revalidated (If-None-Match / If-Modified-Since)\n";
$pass('revalidated', Crawl::urls($urls)->cache($db, ttl: 0));

echo "4) CacheMode::Bypass: fetch fresh, leave the store unchanged\n";
$pass('bypass', Crawl::urls($urls)->cache($db)->cacheMode(CacheMode::Bypass));

array_map(unlink(...), glob($db.'*') ?: []);
