<?php

/**
 * 07 - Query-focused Markdown: BM25 keeps only the blocks that match a question
 *      (crawl4ai BM25ContentFilter), compared with the pruning filter and the full page.
 *
 * Run:      pam examples/07-bm25-focus.php
 * Expected: sizes of full, pruned and BM25-focused Markdown for the asyncio docs page,
 *           then the tightly focused text about task cancellation and timeouts.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Content\Bm25Filter;
use Pam\Crawl\Content\PruningFilter;
use Pam\Crawl\Crawl;

$query = 'cancel a task with a timeout';
$page = Crawl::url('https://docs.python.org/3/library/asyncio-task.html')->get();

$full = $page->markdown->raw;
$pruned = $page->markdown(filter: new PruningFilter(threshold: 0.48));
$focused = $page->markdown(focus: $query);                                   // BM25, default threshold 1.0
$tight = $page->markdown(filter: new Bm25Filter($query, threshold: 4.0));    // keep only strong matches

printf("full          %6d bytes\npruned        %6d bytes\nBM25 (1.0)    %6d bytes\nBM25 (4.0)    %6d bytes   query: \"%s\"\n\n",
    strlen($full), strlen($pruned), strlen($focused), strlen($tight), $query);

$lines = array_values(array_filter(explode("\n", $tight), static fn (string $l): bool => trim($l) !== ''));
foreach (array_slice($lines, 0, 14) as $line) {
    echo mb_strimwidth($line, 0, 110, '...'), "\n";
}
echo count($lines) > 14 ? sprintf("... (%d more lines)\n", count($lines) - 14) : '';
