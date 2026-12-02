<?php

/**
 * 14 - Spread fetching, parsing and extraction over CPU cores with ->workers()->map().
 *      Each worker process crawls a batch; only the (serializable) results come back.
 *
 * Run:      pam examples/14-parallel-workers.php
 * Expected: 20 catalogue pages of books.toscrape.com processed by 4 workers, one line per
 *           page (worker PID, books, cheapest title), then totals. Needs ext-pcntl;
 *           without it the same code runs inline in one process.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Number;
use Pam\Crawl\Page;
use Pam\Crawl\Parallel\Pool;

$urls = array_map(static fn (int $n): string => "https://books.toscrape.com/catalogue/page-{$n}.html", range(1, 20));

$started = microtime(true);
$results = Crawl::urls($urls)
    ->concurrency(2, perHost: 2)        // per worker: 4 workers x 2 = 8 requests in flight at most
    ->workers(4)
    ->map(static function (Page $page): array {
        // runs inside a worker: return plain data, not the Page
        $prices = [];
        foreach ($page->select('article.product_pod') as $card) {
            $title = $card->querySelector('h3 a')?->getAttribute('title') ?? '';
            $prices[$title] = Number::parse($card->querySelector('.price_color')->textContent ?? '') ?? 0.0;   // "£51.77" -> 51.77
        }
        asort($prices);
        return ['url' => $page->url, 'pid' => getmypid(), 'books' => count($prices),
            'cheapest' => (string) array_key_first($prices), 'price' => (float) reset($prices)];
    }, batch: 5);                       // 5 URLs per batch handed to a worker

$books = 0;
$pids = [];
foreach ($results as $r) {
    $books += $r['books'];
    $pids[$r['pid']] = true;
    printf("pid %-7d %-12s %2d books  cheapest £%5.2f  %s\n", $r['pid'], basename($r['url']), $r['books'], $r['price'], mb_strimwidth($r['cheapest'], 0, 40, '...'));
}
printf("\n%d books from %d pages in %.1f s using %d worker processes (pcntl %s)\n",
    $books, count($urls), microtime(true) - $started, count($pids), Pool::supported() ? 'available' : 'missing: ran inline');
