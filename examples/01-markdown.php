<?php

/**
 * 01 - One page to Markdown: full (raw), main content only (fit) and with citations.
 *
 * Run:      pam examples/01-markdown.php
 * Expected: the first lines of each Markdown flavour for a Wikipedia article,
 *           their sizes, and the numbered reference list of the cited version.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;

$page = Crawl::url('https://en.wikipedia.org/wiki/Web_crawler')->get();

// first non-empty lines, each cut to 100 characters
$preview = static fn (string $md, int $lines = 5): string => implode("\n", array_map(
    static fn (string $l): string => mb_strimwidth($l, 0, 100, '...'),
    array_slice(array_values(array_filter(explode("\n", $md), static fn (string $l): bool => trim($l) !== '')), 0, $lines),
));

printf("%d %s (%.2f s, %d words)\n\n", $page->status, $page->meta->title, $page->elapsed, $page->wordCount);

echo "== raw Markdown (whole page): ", strlen($page->markdown->raw), " bytes\n";
echo $preview($page->markdown->raw), "\n\n";

echo "== fit Markdown (main content, boilerplate pruned): ", strlen($page->content->raw), " bytes\n";
echo $preview($page->content->raw), "\n\n";

echo "== with citations: links become ⟨n⟩ and move to a reference list\n";
echo $preview($page->content->withCitations, 4), "\n...\n";
echo $preview($page->content->references, 6), "\n";
