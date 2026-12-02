<?php
require __DIR__ . '/../vendor/autoload.php';
use Pam\Crawl\{Crawl, Page};
use Pam\Crawl\Parallel\Pool;
$urls = array_values(array_filter(array_map('trim', file($argv[1]))));
$workers = (int) ($argv[2] ?? 4);
$t = microtime(true); $n = 0; $md = 0;
$work = static function (array $batch): Generator {
    foreach (Crawl::urls($batch)->concurrency(16)->stream() as $p) {
        yield ['url' => $p->url, 'ok' => $p->ok, 'md' => strlen($p->markdown->raw), 'fit' => strlen($p->content->raw), 'links' => count($p->links)];
    }
};
foreach (Pool::map($urls, $work, $workers, 32) as $r) { $n++; $md += $r['md']; }
$el = microtime(true) - $t;
echo json_encode(['tool' => "pam-crawl x{$workers} workers", 'pages' => $n, 'seconds' => round($el, 3), 'pages_per_sec' => round($n / $el, 1), 'md_mb' => round($md / 1e6, 2)]), "\n";
