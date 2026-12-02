<?php

/**
 * 10 - JavaScript apps without a browser: hydration data the server already shipped
 *      ($page->embedded) and the JSON APIs behind a page ($page->api()).
 *
 * Run:      pam examples/10-hydration-and-api.php
 * Expected: (1) Next.js-style hydration state read from inline HTML and mapped to a DTO;
 *           (2) the WordPress REST endpoints discovered and verified for wordpress.org/news,
 *           with a few fields of the decoded data.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Embedded;

// 1) Hydration data. An app shell has almost no HTML, but its state is in the page.
$shell = <<<'HTML'
    <!doctype html><html><head><title>Store</title></head><body><div id="__next"></div>
    <script id="__NEXT_DATA__" type="application/json">
      {"props":{"pageProps":{"product":{"name":"Trail Shoe","price":89.9,"stock":12,
       "variants":[{"color":"red"},{"color":"blue"}]}}},"page":"/p/[slug]","buildId":"b1"}
    </script></body></html>
    HTML;

final readonly class Product
{
    public function __construct(
        #[Embedded('..product.name')] public string $name,     // '..' searches at any depth
        #[Embedded('..product.price')] public float $price,
        #[Embedded('..product.stock')] public int $stock,
    ) {
    }
}

$page = Crawl::html($shell, 'https://shop.example/p/trail-shoe')->get();
echo "== hydration (offline sample)\n";
printf("app shell: %s, words of HTML text: %d\n", $page->isShell ? 'yes' : 'no', $page->wordCount);
printf("embedded keys: %s\n", implode(', ', array_keys($page->embedded)));
$product = $page->extract(Product::class);
printf("as a DTO: %s, %.2f, %d in stock\n\n", $product?->name, $product?->price, $product?->stock);

// 2) API discovery on a live site: framework routes are derived, then verified with safe GETs
echo "== API discovery: https://wordpress.org/news/\n";
$page = Crawl::url('https://wordpress.org/news/')->get();
printf("embedded state on the live page: %s\n", implode(', ', array_keys($page->embedded)) ?: '-');
foreach ($page->api() as $endpoint) {
    $sample = '';
    if (is_array($endpoint->data)) {
        $first = array_is_list($endpoint->data) ? ($endpoint->data[0] ?? []) : $endpoint->data;
        $sample = is_array($first) ? sprintf('id=%s slug=%s', json_encode($first['id'] ?? null), json_encode($first['slug'] ?? null)) : '';
    }
    printf("  %-10s %-8s %3d %6d B  %s  %s\n", $endpoint->verified ? 'verified' : 'candidate', $endpoint->source, $endpoint->status, $endpoint->bytes, $endpoint->url, $sample);
}
