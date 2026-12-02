<?php

/**
 * 16 - Non-HTML pages: an RSS feed parsed into items, and JSON responses decoded
 *      into arrays ($page->feed, $page->json), fetched together in one crawl.
 *
 * Run:      pam examples/16-feeds-and-json.php
 * Expected: the 5 latest WordPress News posts (date + title), a few fields of a public
 *           GitHub repository (one unauthenticated API call) and httpbin's sample JSON.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;

$pages = Crawl::urls([
    'https://wordpress.org/news/feed/',
    'https://api.github.com/repos/php/php-src',
    'https://httpbin.org/json',
])
    ->anyContentType()                                     // keep XML and JSON bodies
    ->header('Accept', 'application/json, application/rss+xml;q=0.9, */*;q=0.5')
    ->all();

foreach ($pages as $page) {
    echo "== {$page->status} {$page->url} (", $page->response->contentType(), ")\n";
    if (!$page->ok) {
        echo "   failed: {$page->error}\n\n";
        continue;
    }
    if ($page->feed !== null) {
        printf("feed \"%s\", %d items\n", $page->feed->title, count($page->feed->items));
        foreach (array_slice($page->feed->items, 0, 5) as $item) {
            printf("  %s  %s\n", date('Y-m-d', strtotime($item['date']) ?: 0), mb_strimwidth($item['title'], 0, 70, '...'));
        }
    } elseif (is_array($page->json) && isset($page->json['full_name'])) {
        $repo = $page->json;
        printf("repository %s: %s\n  language %s, %s stars, %s forks, default branch %s\n",
            $repo['full_name'], $repo['description'] ?? '', $repo['language'] ?? '-',
            number_format((int) ($repo['stargazers_count'] ?? 0)), number_format((int) ($repo['forks_count'] ?? 0)), $repo['default_branch'] ?? '-');
    } elseif (is_array($page->json)) {
        $slides = $page->json['slideshow']['slides'] ?? [];
        printf("slideshow \"%s\" with %d slides: %s\n", $page->json['slideshow']['title'] ?? '-', count($slides),
            implode(' | ', array_column($slides, 'title')));
    }
    echo "\n";
}
