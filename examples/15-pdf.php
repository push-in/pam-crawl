<?php

/**
 * 15 - PDFs: stream a PDF to disk, then read its metadata, text (as Markdown) and links
 *      with the built-in parser (poppler's pdftotext is used when installed).
 *
 * Run:      pam examples/15-pdf.php
 * Expected: RFC 9309 (Robots Exclusion Protocol): file size, title/pages/producer,
 *           the abstract from its text and the first URI links found in the PDF.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;

$dir = sys_get_temp_dir().'/pam-crawl-example-15';
$started = microtime(true);

$page = Crawl::url('https://www.rfc-editor.org/rfc/rfc9309.pdf')
    ->downloads($dir, maxBytes: 20 * 1024 * 1024)   // non-HTML bodies are streamed to this directory
    ->get();

$pdf = $page->pdf;
if ($pdf === null) {
    exit(sprintf("not a PDF (%d %s)\n", $page->status, $page->error ?? $page->response->contentType()));
}

printf("%d  %s -> %s (%d KB, %.1f s)\n\n", $page->status, $page->url, $page->file, filesize((string) $page->file) / 1024, microtime(true) - $started);

$info = $pdf->info();
foreach (['title', 'pages', 'page_size', 'producer', 'created', 'pdf_version'] as $key) {
    printf("%-12s %s\n", $key, $info[$key] ?? '-');
}
printf("%-12s %s\n\n", 'engine', $pdf->engine());

$lines = array_values(array_filter(array_map('trim', explode("\n", $pdf->text())), static fn (string $l): bool => $l !== ''));
$abstract = (int) array_search('Abstract', $lines, true);
echo "== text (", count($lines), " non-empty lines), from the abstract:\n";
foreach (array_slice($lines, $abstract, 6) as $line) {
    echo '  ', mb_strimwidth($line, 0, 100, '...'), "\n";
}

$links = $pdf->links();
echo "\n== ", count($links), " URI links, first 5:\n";
foreach (array_slice($links, 0, 5) as $link) {
    echo "  $link\n";
}

array_map(unlink(...), glob($dir.'/*') ?: []);
@rmdir($dir);
