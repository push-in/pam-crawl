<?php
require __DIR__ . '/../vendor/autoload.php';
use Pam\Crawl\Crawl;
$out = $argv[1]; $n = 0; $t = microtime(true);
foreach ([['https://books.toscrape.com/', 250, []], ['https://docs.python.org/3/library/', 150, ['/3/library/*']], ['https://quotes.toscrape.com/', 60, []]] as [$seed, $limit, $only]) {
  $c = Crawl::site($seed)->depth(3)->limit($limit)->concurrency(12, 6);
  if ($only) $c = $c->only(...$only);
  foreach ($c->stream() as $p) {
    if (!$p->ok) continue;
    $u = parse_url($p->url); $path = $u['host'] . ($u['path'] ?? '/');
    if (str_ends_with($path, '/')) $path .= 'index.html';
    @mkdir(dirname("$out/$path"), 0775, true);
    file_put_contents("$out/$path", $p->html);
    file_put_contents("$out/urls.txt", $path . "\n", FILE_APPEND); $n++;
  }
}
printf("%d pages mirrored in %.1fs\n", $n, microtime(true)-$t);
