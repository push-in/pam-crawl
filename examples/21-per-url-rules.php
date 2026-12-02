<?php

/**
 * 21 - Per-URL rules with when(): one crawl, different content options per URL pattern
 *      (crawl4ai url_matcher + per-URL configs). Transport settings stay global.
 *
 * Run:      pam examples/21-per-url-rules.php
 * Expected: a short Markdown excerpt per page: product pages keep only the product block,
 *           category pages only the book list, quotes only the quotes (tags removed), other pages
 *           get the default main-content Markdown.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Crawler;

$pages = Crawl::urls([
    'https://books.toscrape.com/catalogue/a-light-in-the-attic_1000/index.html',
    'https://books.toscrape.com/catalogue/category/books/poetry_23/index.html',
    'https://quotes.toscrape.com/tag/humor/',
    'https://example.com/',
])
    ->concurrency(4, perHost: 2)
    // first matching rule wins; patterns are globs over the full URL, "/path/*" prefixes or "^regex$"
    ->when('*/catalogue/category/*', fn (Crawler $c): Crawler => $c->target('ol.row')->withoutImages())
    ->when('*/catalogue/*/index.html', fn (Crawler $c): Crawler => $c->selector('article.product_page')->exclude('#product_gallery'))
    ->when('*quotes.toscrape.com/*', fn (Crawler $c): Crawler => $c->target('div.quote')->exclude('div.tags'))
    ->all();

foreach ($pages as $page) {
    $md = trim(preg_replace("/\n{2,}/", "\n", $page->content->raw) ?? '');
    printf("== %s (%d bytes of Markdown)\n%s\n\n", $page->url, strlen($md),
        implode("\n", array_map(static fn (string $l): string => '  '.mb_strimwidth($l, 0, 96, '...'), array_slice(explode("\n", $md), 0, 4))));
}
