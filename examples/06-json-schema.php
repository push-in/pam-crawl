<?php

/**
 * 06 - crawl4ai-style JSON CSS schema extraction (JsonCssExtractionStrategy), with a
 *      nested list and an absolute attribute; also prints the schema as a PHP class.
 *
 * Run:      pam examples/06-json-schema.php
 * Expected: the 10 quotes of the first page as arrays (text, author, author URL, tags),
 *           and the first lines of the DTO class generated from the same schema.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Schema;

// The same JSON you would pass to crawl4ai's JsonCssExtractionStrategy
$schema = Schema::fromJson(<<<'JSON'
    {
      "name": "Quotes",
      "absoluteUrls": true,
      "baseSelector": "div.quote",
      "fields": [
        {"name": "text",       "selector": "span.text",        "type": "text"},
        {"name": "author",     "selector": "small.author",     "type": "text"},
        {"name": "author_url", "selector": "span a",           "type": "attribute", "attribute": "href"},
        {"name": "tags",       "selector": "a.tag",            "type": "list",
         "fields": [{"name": "tag", "type": "text"}]}
      ]
    }
    JSON);

$page = Crawl::url('https://quotes.toscrape.com/')->get();
$quotes = $schema->extract($page);

foreach ($quotes as $q) {
    $tags = implode(', ', array_column($q['tags'] ?? [], 'tag'));
    printf("%s %s\n%s [%s]\n", mb_str_pad($q['author'], 18), mb_strimwidth($q['text'], 0, 80, '...'), str_repeat(' ', 18), $tags);
}
printf("\n%d quotes; first author page: %s\n\n", count($quotes), $quotes[0]['author_url'] ?? '-');

echo "== the schema as a PHP DTO (Schema::toPhpClass)\n";
echo implode("\n", array_slice(explode("\n", $schema->toPhpClass('App\\Quote')), 0, 14)), "\n...\n";
