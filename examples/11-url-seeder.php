<?php

/**
 * 11 - URL discovery without crawling: read a site's sitemap, fetch only each
 *      page's <head>, and rank the URLs by BM25 relevance to a query.
 *
 * Run:      pam examples/11-url-seeder.php
 * Expected: how many URLs the php.net sitemap lists, then the 8 best matches for
 *           "PHP changelog" with their score and <title>. Heads are cached in a temp dir.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Seed\UrlSeeder;

$started = microtime(true);
$seeder = UrlSeeder::for('www.php.net')
    ->sources('sitemap')                                // or 'sitemap+cc' to add the Common Crawl index
    ->hitsPerSecond(10)                                 // polite: at most 10 requests per second
    ->cache(sys_get_temp_dir().'/pam-crawl-example-11');

// 1) Discovery only: no page is downloaded
$all = $seeder->urls();
printf("sitemap: %d URLs (%.1f s), e.g. %s\n\n", count($all), microtime(true) - $started, $all[1]->url ?? '-');

// 2) Fetch every <head> (title, meta, JSON-LD) and score it against the query.
//    Scoring the whole set before cutting keeps BM25's IDF meaningful.
$ranked = $seeder->extractHead()->query('PHP changelog')->scoreThreshold(0.2)->urls();
foreach (array_slice($ranked, 0, 8) as $seed) {
    printf("%.2f  %-42s %s\n", $seed->score, $seed->url, $seed->head?->title);
}
printf("\n%d of %d URLs scored >= 0.2 in %.1f s\n", count($ranked), count($all), microtime(true) - $started);
