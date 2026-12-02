<?php

/**
 * 19 - Pattern extraction without selectors or an LLM (crawl4ai RegexExtractionStrategy):
 *      built-in patterns (email, URL, ISO date...) plus a custom one, over the page text.
 *
 * Run:      pam examples/19-regex-extraction.php
 * Expected: counts per label and a few unique values each for the PHP mailing-lists page
 *           (list addresses, URLs, dates) and a custom "PHP x.y" version pattern.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Input;
use Pam\Crawl\Extract\RegexExtractor;

$extractor = new RegexExtractor(
    RegexExtractor::EMAIL | RegexExtractor::URL | RegexExtractor::DATE_ISO | RegexExtractor::DATE_US,
    custom: ['php_version' => 'PHP \d+\.\d+'],   // Python-style regex, case-insensitive like crawl4ai
    input: Input::Html,                           // search the raw HTML (also: Markdown, Text, FitHtml...)
);

$matches = $extractor->extract(Crawl::url('https://www.php.net/mailing-lists.php')->get());

$byLabel = [];
foreach ($matches as $m) {
    $byLabel[$m['label']][$m['value']] = true;
}
ksort($byLabel);
foreach ($byLabel as $label => $values) {
    printf("%-12s %3d unique  %s\n", $label, count($values), implode('  ', array_map(
        static fn (string $v): string => mb_strimwidth($v, 0, 45, '...'), array_slice(array_keys($values), 0, 3))));
}
printf("\n%d matches in total\n", count($matches));
