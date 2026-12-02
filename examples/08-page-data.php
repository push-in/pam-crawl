<?php

/**
 * 08 - Everything else a page carries: metadata, links (internal/external), images
 *      with relevance scores, tables (as Markdown/CSV) and JSON-LD.
 *
 * Run:      pam examples/08-page-data.php
 * Expected: a compact report of one Wikipedia article: title/language/canonical,
 *           link counts with samples, top-scored images, the best data table and the JSON-LD node.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Result\Table;

$page = Crawl::url('https://en.wikipedia.org/wiki/Python_(programming_language)')
    ->excludeSocialLinks()
    ->get();

$m = $page->meta;
echo "== metadata\n";
printf("title: %s\nlang: %s  canonical: %s\nopen graph: %s\n\n", $m->title, $m->lang, $m->canonical, implode(', ', array_keys($m->og)) ?: '-');

echo "== links\n";
printf("%d internal, %d external\n", count($page->links->internal), count($page->links->external));
foreach (array_slice($page->links->matching('*/wiki/Guido*'), 0, 2) as $link) {
    printf("  internal: %-22s %s\n", $link->text, $link->url);
}
foreach (array_slice(array_filter($page->links->external, static fn ($l): bool => str_contains($l->url, 'python.org')), 0, 3) as $link) {
    printf("  external: %s\n", mb_strimwidth($link->url, 0, 80, '...'));
}

echo "\n== images (", count($page->images), " found, highest score first)\n";
$images = $page->images;
usort($images, static fn ($a, $b): int => $b->score <=> $a->score);
foreach (array_slice($images, 0, 3) as $img) {
    printf("  score %d  %s\n           alt: %s\n", $img->score, mb_strimwidth(basename(parse_url($img->src, PHP_URL_PATH) ?: $img->src), 0, 60, '...'),
        mb_strimwidth($img->alt ?: $img->description, 0, 70, '...') ?: '-');
}

echo "\n== tables (", count($page->tables), " found); the highest-scored one, first rows and columns\n";
$tables = $page->tables;
usort($tables, static fn (Table $a, Table $b): int => $b->score <=> $a->score);
if ($tables !== []) {
    $best = $tables[0];
    $cut = static fn (array $row): array => array_map(static fn ($c): string => mb_strimwidth((string) $c, 0, 28, '...'), array_slice($row, 0, 4));
    echo (new Table($cut($best->headers), array_map($cut, array_slice($best->rows, 0, 5)), $best->caption))->toMarkdown(), "\n";
    printf("(%d rows; full table as CSV: %d bytes)\n", count($best->rows), strlen($best->toCsv()));
}

echo "\n== JSON-LD\n";
foreach ($page->jsonLd as $node) {
    printf("  @type %s, name \"%s\", publisher %s, modified %s\n", json_encode($node['@type'] ?? null),
        $node['name'] ?? '-', $node['publisher']['name'] ?? '-', $node['dateModified'] ?? '-');
}
