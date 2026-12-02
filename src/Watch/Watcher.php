<?php

declare(strict_types=1);

namespace Pam\Crawl\Watch;

use Pam\Crawl\Crawler;
use Pam\Crawl\Page;

/**
 * Change monitoring (not in crawl4ai): snapshots each page's main content in
 * SQLite and reports what changed since the previous run.
 *
 *   $w = new Watcher(Crawl::urls($urls)->cache(false), '.cache/watch.sqlite');
 *   foreach ($w->check() as $diff) { if ($diff->changed()) notify($diff->summary()); }
 *   $w->every(3600, fn (Diff $d) => notify($d->summary()));   // long-running (PAM worker / systemd)
 */
final class Watcher
{
    private \PDO $db;

    /** @param (\Closure(Page): string)|null $view what to compare; default: main-content Markdown */
    public function __construct(
        private readonly Crawler $crawler,
        string $path = '.cache/pam-crawl-watch.sqlite',
        private readonly ?\Closure $view = null,
        private readonly bool $ignoreNumbers = false,
    ) {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        $this->db = new \PDO('sqlite:' . $path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode=WAL; CREATE TABLE IF NOT EXISTS snapshots (url TEXT PRIMARY KEY, hash TEXT NOT NULL, body BLOB NOT NULL, at TEXT NOT NULL)');
    }

    /** @return \Generator<int, Diff> one Diff per successfully fetched page */
    public function check(): \Generator
    {
        $select = $this->db->prepare('SELECT hash, body, at FROM snapshots WHERE url = ?');
        $upsert = $this->db->prepare('INSERT OR REPLACE INTO snapshots (url, hash, body, at) VALUES (?, ?, ?, ?)');
        foreach ($this->crawler->stream() as $page) {
            if (!$page->ok) {
                continue;
            }
            $view = $this->view !== null ? ($this->view)($page) : $page->content->raw;
            $comparable = $this->ignoreNumbers ? (preg_replace('/\d+/', '#', $view) ?? $view) : $view;
            $hash = hash('xxh128', $comparable);
            $now = gmdate('c');
            $select->execute([$page->url]);
            $row = $select->fetch(\PDO::FETCH_NUM);
            $select->closeCursor();
            if ($row === false) {
                $diff = new Diff($page->url, [], [], null, $now, true);
            } elseif ($row[0] === $hash) {
                $diff = new Diff($page->url, [], [], is_scalar($row[2]) ? (string) $row[2] : '', $now);
            } else {
                $previous = is_string($row[1]) ? gzuncompress($row[1]) : false;
                $diff = Diff::between($page->url, $previous === false ? '' : $previous, $view, is_scalar($row[2]) ? (string) $row[2] : '', $now);
            }
            if ($row === false || $row[0] !== $hash) {
                $upsert->execute([$page->url, $hash, gzcompress($view), $now]);
            }
            $page->free();
            yield $diff;
        }
    }

    /**
     * Blocking loop: re-check every $seconds, calling $onChange for real changes.
     * @param callable(Diff): mixed $onChange
     */
    public function every(float $seconds, callable $onChange, ?int $rounds = null): void
    {
        for ($round = 0; $rounds === null || $round < $rounds; ++$round) {
            $started = microtime(true);
            foreach ($this->check() as $diff) {
                if ($diff->changed()) {
                    $onChange($diff);
                }
            }
            $sleep = $seconds - (microtime(true) - $started);
            if ($sleep > 0 && ($rounds === null || $round + 1 < $rounds)) {
                function_exists('Pam\Async\delay') ? \Pam\Async\delay($sleep) : usleep((int) ($sleep * 1e6));
            }
        }
    }
}
