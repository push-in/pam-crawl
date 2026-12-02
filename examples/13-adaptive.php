<?php

/**
 * 13 - Adaptive crawling: follow the most promising links only until the collected
 *      pages answer a question well enough (coverage, consistency, saturation).
 *
 * Run:      pam examples/13-adaptive.php
 * Expected: the pages visited (at most 10), the confidence metrics when it stopped,
 *           and the three most relevant pages with a snippet (about 5-10 s).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Adaptive\AdaptiveCrawler;
use Pam\Crawl\Adaptive\Config;

$started = microtime(true);
$question = 'how to cancel an asyncio task with a timeout';

$adaptive = new AdaptiveCrawler(
    new Config(confidenceThreshold: 0.7, maxPages: 10, maxDepth: 2, topKLinks: 3), // at most 3 links followed per page
    cache: sys_get_temp_dir().'/pam-crawl-example-13',   // link-preview heads cache
);
$state = $adaptive->digest('https://docs.python.org/3/library/asyncio.html', $question);

foreach ($state->crawlOrder as $i => $url) {
    printf("%2d. %s\n", $i + 1, $url);
}
$stats = $adaptive->coverageStats();
printf("\nconfidence %.2f (%s): coverage %.2f, consistency %.2f, saturation %.2f; %d pages in %.1f s\n\n",
    $adaptive->confidence(), $adaptive->isSufficient() ? 'sufficient' : 'below the 0.70 threshold, link budget used up',
    $stats['coverage'], $stats['consistency'], $stats['saturation'], count($state->crawlOrder), microtime(true) - $started);

echo "most relevant pages:\n";
foreach ($adaptive->relevantContent(3) as $hit) {
    // a short snippet around the first mention of "cancel"
    $at = max(0, (int) mb_stripos($hit['content'], 'cancel') - 30);
    $snippet = preg_replace('/\s+/', ' ', mb_substr($hit['content'], $at, 300)) ?? '';
    printf("  %.2f  %s\n        %s\n", $hit['score'], $hit['url'], mb_strimwidth($snippet, 0, 100, '...'));
}
