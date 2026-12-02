<?php

/**
 * 12 - Map a domain without deep crawling: robots.txt rules, homepage links and probed
 *      common paths (soft-404s filtered out), merged and de-duplicated, with each <head>.
 *
 * Run:      pam examples/12-domain-mapper.php
 * Expected: up to 15 URLs of quotes.toscrape.com, each with the sources that found it
 *           and its <title>, plus a count per source (about 10-20 s).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Seed\DomainMapper;

$started = microtime(true);
$urls = DomainMapper::for('quotes.toscrape.com')
    ->sources('robots+homepage+probe')   // also: sitemap, feed, cc (Common Crawl), wayback, crt
    ->probePaths('/', '/login', '/about', '/tag/love/', '/random')
    ->includeSubdomains(false)
    ->hitsPerSecond(10)
    ->limit(15)
    ->cache(sys_get_temp_dir().'/pam-crawl-example-12')
    ->scan();

$perSource = [];
foreach ($urls as $seed) {
    foreach (explode('+', $seed->source) as $source) {
        $perSource[$source] = ($perSource[$source] ?? 0) + 1;
    }
    printf("%-46s %-16s %s\n", mb_strimwidth($seed->url, 0, 46, '...'), $seed->source, mb_strimwidth($seed->head?->title ?? '', 0, 30, '...'));
}
printf("\n%d URLs in %.1f s; found by: %s\n", count($urls), microtime(true) - $started, json_encode($perSource));
