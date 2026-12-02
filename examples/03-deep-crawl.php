<?php

/**
 * 03 - Deep crawl a documentation section: only() globs, depth and page limits, robots.txt.
 *
 * Run:      pam examples/03-deep-crawl.php
 * Expected: up to 15 pages of the Python tutorial, breadth-first, each with its depth,
 *           parent page and word count.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Page;

$started = microtime(true);

$count = Crawl::site('https://docs.python.org/3/tutorial/index.html')
    ->only('/3/tutorial/*')        // stay inside the tutorial
    ->ignoreQueryStrings()
    ->depth(2)                     // seed = depth 0
    ->limit(15)                    // stop after 15 pages
    ->concurrency(4, perHost: 4)
    ->respectRobots()
    ->each(function (Page $page): void {
        printf("d%d  %3d  %5d words  %-48s  <- %s\n",
            $page->depth, $page->status, $page->wordCount,
            parse_url($page->url, PHP_URL_PATH),
            $page->parent !== null ? basename((string) parse_url($page->parent, PHP_URL_PATH)) : '(seed)');
    });

printf("\n%d pages in %.1f s\n", $count, microtime(true) - $started);
