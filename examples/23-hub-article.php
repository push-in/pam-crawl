<?php

/**
 * 23 - Crawler Hub: ready-made named crawlers. The built-in "article" crawler returns
 *      title, authors, dates, description, image and the body as Markdown, and says
 *      where each field came from (JSON-LD, Open Graph, meta tags or the page).
 *      Your own #[AsCrawler] classes are discovered the same way.
 *
 * Run:      pam examples/23-hub-article.php
 * Expected: the registered crawler names, then the latest WordPress News post (taken from
 *           its RSS feed) as an article record, and the custom "headings" crawler output.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Hub\AsCrawler;
use Pam\Crawl\Hub\Crawler;
use Pam\Crawl\Hub\Hub;

/** A custom hub crawler: the outline of a page. */
#[AsCrawler('headings', description: 'Outline (h1-h3) of a page')]
final class HeadingsCrawler implements Crawler
{
    public function run(string $url, array $options = []): array
    {
        $page = Crawl::url($url)->get();
        $out = [];
        foreach ($page->select('main h1, main h2, main h3, article h1, article h2, article h3') as $h) {
            $out[] = str_repeat('  ', (int) substr($h->tagName, 1) - 1).trim($h->textContent ?? '');
        }
        return ['url' => $url, 'headings' => array_values(array_unique($out))];
    }
}

echo "hub crawlers: ", implode(', ', Hub::names()), "\n\n";

$feed = Crawl::url('https://wordpress.org/news/feed/')->get()->feed;
$url = $feed->items[0]['link'] ?? 'https://wordpress.org/news/';

$article = Hub::get('article')?->run($url) ?? [];
foreach (['title', 'published', 'modified', 'site_name', 'language', 'image', 'word_count'] as $key) {
    printf("%-11s %s\n", $key, mb_strimwidth((string) json_encode($article[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 90, '...'));
}
printf("%-11s %s\n", 'sources', json_encode($article['sources'] ?? []));
printf("%-11s %s\n\n", 'body', mb_strimwidth(preg_replace('/\s+/', ' ', (string) ($article['body'] ?? '')) ?? '', 0, 160, '...'));

$outline = Hub::run('headings', $url);
echo "headings crawler: ", count($outline['headings']), " headings\n";
foreach (array_slice($outline['headings'], 0, 6) as $h) {
    echo "  ", mb_strimwidth($h, 0, 80, '...'), "\n";
}
