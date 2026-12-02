<?php
// Usage: pam bench/pam_bench.php urls.txt [concurrency] [mode: md|fit|both]
require __DIR__ . '/../vendor/autoload.php';

use Pam\Crawl\Crawl;

$urls = array_values(array_filter(array_map('trim', file($argv[1]))));
$concurrency = (int) ($argv[2] ?? 16);
$mode = $argv[3] ?? 'both';
$t = microtime(true);
$ok = 0; $bytes = 0; $mdBytes = 0; $fitBytes = 0;
foreach (Crawl::urls($urls)->concurrency($concurrency, $concurrency)->cache(false)->stream() as $page) {
    if (!$page->ok) { fwrite(STDERR, "fail {$page->url}: {$page->error}\n"); continue; }
    $ok++;
    $bytes += strlen($page->html);
    if ($mode !== 'fit') { $mdBytes += strlen($page->markdown->raw); $page->links; $page->images; $page->meta; }
    if ($mode !== 'md') { $fitBytes += strlen($page->content->raw); }
    $page->free();
}
$elapsed = microtime(true) - $t;
preg_match('/VmHWM:\s+(\d+)/', (string) file_get_contents('/proc/self/status'), $m);
echo json_encode(['tool' => 'pam-crawl', 'pages' => $ok, 'seconds' => round($elapsed, 3), 'pages_per_sec' => round($ok / $elapsed, 1),
    'html_mb' => round($bytes / 1e6, 1), 'md_mb' => round($mdBytes / 1e6, 2), 'fit_mb' => round($fitBytes / 1e6, 2),
    'peak_rss_mb' => round(((int) ($m[1] ?? 0)) / 1024, 1)]), "\n";
