<?php

/**
 * 18 - Export: stream pages to JSONL while crawling (a hook, nothing buffered) and write
 *      extracted DTOs to CSV.
 *
 * Run:      pam examples/18-export.php
 * Expected: 3 quote pages written to a JSONL file (one line per page) and their 30
 *           quotes to a CSV file in the temp directory; the first lines of each are printed.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Export\Csv;
use Pam\Crawl\Export\Jsonl;
use Pam\Crawl\Extract\Css;
use Pam\Crawl\Extract\Item;
use Pam\Crawl\Page;

#[Item('div.quote')]
final readonly class Quote
{
    /** @param list<string> $tags */
    public function __construct(
        #[Css('small.author')] public string $author,
        #[Css('span.text')] public string $text,
        #[Css('a.tag', all: true)] public array $tags = [],
    ) {
    }
}

$jsonl = sys_get_temp_dir().'/pam-crawl-example-18.jsonl';
$csv = sys_get_temp_dir().'/pam-crawl-example-18.csv';
@unlink($jsonl);

$quotes = Crawl::urls(['https://quotes.toscrape.com/page/1/', 'https://quotes.toscrape.com/page/2/', 'https://quotes.toscrape.com/page/3/'])
    // one JSON object per page, written as each page arrives; the map keeps rows small
    ->onPage(new Jsonl($jsonl, static fn (Page $p): array => [
        'url' => $p->url, 'status' => $p->status, 'title' => $p->meta->title, 'words' => $p->wordCount,
        'markdown' => mb_substr($p->content->raw, 0, 120),
    ]))
    ->extractAll(Quote::class);


$rows = Csv::write($csv, $quotes);   // arrays become JSON cells

printf("JSONL: %s (%d lines, %d bytes)\n", $jsonl, count(file($jsonl) ?: []), filesize($jsonl));
echo '  ', mb_strimwidth((string) (file($jsonl)[0] ?? ''), 0, 150, '...'), "\n\n";

printf("CSV:   %s (%d rows, %d bytes)\n", $csv, $rows, filesize($csv));
foreach (array_slice(file($csv) ?: [], 0, 3) as $line) {
    echo '  ', mb_strimwidth(rtrim($line), 0, 120, '...'), "\n";
}
