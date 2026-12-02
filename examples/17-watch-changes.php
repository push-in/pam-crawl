<?php

/**
 * 17 - Change monitoring: snapshot pages in SQLite and report what changed between
 *      checks, line by line. Here two checks run back to back.
 *
 * Run:      pam examples/17-watch-changes.php
 * Expected: first check: every page is "first seen"; second check: example.com unchanged,
 *           httpbin.org/uuid changed (a new random UUID on every request) with its diff.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Watch\Watcher;

$db = sys_get_temp_dir().'/pam-crawl-example-17.sqlite';
array_map(unlink(...), glob($db.'*') ?: []);

$watcher = new Watcher(
    Crawl::urls(['https://example.com/', 'https://httpbin.org/uuid'])->cache(false),
    $db,
);

foreach ([1, 2] as $round) {
    echo "== check {$round}\n";
    foreach ($watcher->check() as $diff) {
        $state = match (true) {
            $diff->firstSeen => 'first seen',
            $diff->changed() => sprintf('CHANGED (+%d / -%d lines)', count($diff->added), count($diff->removed)),
            default => 'unchanged',
        };
        printf("  %-26s %s\n", $diff->url, $state);
        if (!$diff->firstSeen && $diff->changed()) {
            echo '    ', str_replace("\n", "\n    ", $diff->summary(4)), "\n";
        }
    }
}

// For a long-running monitor (PAM worker, systemd, cron):
//   $watcher->every(3600, fn (Diff $d) => notify($d->summary()));
array_map(unlink(...), glob($db.'*') ?: []);
