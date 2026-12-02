<?php

/**
 * 22 - Skip near-duplicate pages (same content under different URLs) with SimHash.
 *
 * Run:      pam examples/22-dedupe.php
 * Expected: 6 URLs where 3 are aliases of others; without dedupe all 6 come back, with
 *           dedupeContent() only the 3 distinct pages do. Pairwise SimHash distances shown.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Text\SimHash;

$urls = [
    'https://quotes.toscrape.com/',
    'https://quotes.toscrape.com/page/1/',             // same content as /
    'https://quotes.toscrape.com/page/2/',
    'https://books.toscrape.com/index.html',
    'https://books.toscrape.com/catalogue/page-1.html', // same book list as index.html
    'https://quotes.toscrape.com/page/2/?ref=feed',     // tracking variant of /page/2/
];

$all = Crawl::urls($urls)->concurrency(2)->all();
echo "without dedupe: ", count($all), " pages\n";

$hashes = [];
foreach ($all as $page) {
    $hashes[$page->url] = $page->simhash;   // 64-bit SimHash of the main content
}
$keys = array_keys($hashes);
foreach ($keys as $i => $a) {
    foreach (array_slice($keys, $i + 1) as $b) {
        $distance = SimHash::distance($hashes[$a], $hashes[$b]);
        if ($distance <= 3) {
            printf("  distance %d: %s ~ %s\n", $distance, $a, $b);
        }
    }
}

$unique = Crawl::urls($urls)->concurrency(2)->dedupeContent(bits: 3)->all();
echo "\nwith dedupeContent(): ", count($unique), " pages\n";
foreach ($unique as $page) {
    echo "  {$page->url}\n";
}
