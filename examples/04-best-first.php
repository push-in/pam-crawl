<?php

/**
 * 04 - Best-first crawl: the frontier visits the most relevant links first.
 *
 * Run:      pam examples/04-best-first.php
 * Expected: 10 PHP manual pages, visited in order of keyword score (arrays and sorting
 *           first), each with the score the frontier gave it.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Frontier\Score;
use Pam\Crawl\Page;

$crawler = Crawl::site('https://www.php.net/manual/en/book.array.php')
    ->only('/manual/en/*')
    ->depth(2)
    ->limit(10)
    ->concurrency(2, perHost: 2)
    ->respectRobots()
    // URL/anchor keyword relevance plus a small preference for shallow pages
    ->prioritize(Score::all(
        Score::keywords('sort', 'array', 'usort')->weight(1.0),
        Score::depth(optimal: 1)->weight(0.2),
    ));

foreach ($crawler->stream() as $i => $page) {
    /** @var Page $page */
    printf("%2d. score %.2f  d%d  %s\n", $i + 1, $page->response->request->score, $page->depth,
        mb_strimwidth($page->meta->title, 0, 70, '...'));
}
