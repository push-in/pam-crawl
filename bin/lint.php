<?php
$bad = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1] ?? __DIR__ . '/..', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/vendor/')) continue;
    try { token_get_all(file_get_contents($p), TOKEN_PARSE); } catch (ParseError $e) { $bad++; echo "$p:{$e->getLine()}: {$e->getMessage()}\n"; }
}
echo $bad ? "$bad file(s) with errors\n" : "lint ok\n";
exit($bad ? 1 : 0);
