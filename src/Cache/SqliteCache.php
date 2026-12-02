<?php

declare(strict_types=1);

namespace Pam\Crawl\Cache;

use Pam\Crawl\Fetch\Response;

/**
 * On-disk HTTP cache in one SQLite file (WAL). Bodies are zstd/gzip-compressed;
 * `prune()` keeps the file bounded by age and entry count.
 */
final class SqliteCache implements Cache
{
    private \PDO $db;
    private ?\PDOStatement $select = null;
    private ?\PDOStatement $upsert = null;

    public function __construct(string $path, private readonly int $maxEntries = 200_000)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        $this->db = new \PDO('sqlite:' . $path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA busy_timeout=5000;
            CREATE TABLE IF NOT EXISTS pages (
                url TEXT PRIMARY KEY, final_url TEXT NOT NULL, status INTEGER NOT NULL,
                headers TEXT NOT NULL, body BLOB NOT NULL, stored_at REAL NOT NULL);
            CREATE INDEX IF NOT EXISTS pages_stored ON pages(stored_at);');
    }

    public function get(string $url): ?CachedEntry
    {
        $this->select ??= $this->db->prepare('SELECT final_url, status, headers, body, stored_at FROM pages WHERE url = ?');
        $this->select->execute([$url]);
        $row = $this->select->fetch(\PDO::FETCH_NUM);
        $this->select->closeCursor();
        if ($row === false || !is_string($row[3] ?? null)) {
            return null;
        }
        $body = @gzuncompress($row[3]);
        if ($body === false) {
            return null;
        }
        [$finalUrl, $status, $headers, , $storedAt] = $row;
        return new CachedEntry(
            $url,
            is_scalar($finalUrl) ? (string) $finalUrl : '',
            is_numeric($status) ? (int) $status : 0,
            self::headers(is_string($headers) ? json_decode($headers, true) : null),
            $body,
            is_numeric($storedAt) ? (float) $storedAt : 0.0,
        );
    }

    /** @return array<string, list<string>> */
    private static function headers(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $name => $values) {
            if (!is_array($values)) {
                continue;
            }
            $list = [];
            foreach ($values as $v) {
                if (is_scalar($v)) {
                    $list[] = (string) $v;
                }
            }
            $out[(string) $name] = $list;
        }
        return $out;
    }

    public function put(Response $response): void
    {
        $this->upsert ??= $this->db->prepare('INSERT OR REPLACE INTO pages (url, final_url, status, headers, body, stored_at) VALUES (?, ?, ?, ?, ?, ?)');
        $keep = array_intersect_key($response->headers, array_flip(['content-type', 'etag', 'last-modified', 'content-language', 'date', 'x-robots-tag', 'link']));
        $this->upsert->bindValue(1, $response->request->url);
        $this->upsert->bindValue(2, $response->url);
        $this->upsert->bindValue(3, $response->status, \PDO::PARAM_INT);
        $this->upsert->bindValue(4, json_encode($keep, JSON_UNESCAPED_SLASHES));
        $this->upsert->bindValue(5, gzcompress($response->body, 6), \PDO::PARAM_LOB);
        $this->upsert->bindValue(6, microtime(true));
        $this->upsert->execute();
    }

    public function touch(string $url): void
    {
        $this->db->prepare('UPDATE pages SET stored_at = ? WHERE url = ?')->execute([microtime(true), $url]);
    }

    public function prune(float $maxAgeSeconds): int
    {
        $deleted = $this->db->exec('DELETE FROM pages WHERE stored_at < ' . (microtime(true) - $maxAgeSeconds));
        $deleted += (int) $this->db->exec('DELETE FROM pages WHERE url IN (SELECT url FROM pages ORDER BY stored_at DESC LIMIT -1 OFFSET ' . $this->maxEntries . ')');
        return (int) $deleted;
    }
}
