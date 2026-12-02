<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/**
 * On-disk cache for discovery work: small JSON documents (one head / live check /
 * scan per file) and streamed JSONL lists (sitemap and Common Crawl URL lists).
 * Freshness is the file mtime against a TTL. Lists are written to a temp file
 * and only renamed into place when complete, so an early stop never leaves a
 * truncated list behind. A null directory disables caching.
 */
final class SeedCache
{
    public function __construct(
        public readonly ?string $dir = null,
        /** seconds */
        public readonly float $ttl = 7 * 86400.0,
    ) {
    }

    public static function default(): self
    {
        return new self((getcwd() ?: '.') . '/.cache/seeder');
    }

    public function enabled(): bool
    {
        return $this->dir !== null;
    }

    /** @return array<string, mixed>|null */
    public function get(string $kind, string $key, ?float $ttl = null): ?array
    {
        $path = $this->path($kind, $key, 'json');
        if ($path === null || !$this->fresh($path, $ttl)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? Data::map($data) : null;
    }

    /** @param array<string, mixed> $data */
    public function put(string $kind, string $key, array $data): void
    {
        $path = $this->path($kind, $key, 'json', create: true);
        if ($path === null) {
            return;
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $path);
        }
    }

    /**
     * Stream a cached list. Null when missing/stale.
     * @return \Generator<int, string>|null
     */
    public function lines(string $kind, string $key, ?float $ttl = null): ?\Generator
    {
        $path = $this->path($kind, $key, 'jsonl');
        if ($path === null || !$this->fresh($path, $ttl)) {
            return null;
        }
        return (static function () use ($path): \Generator {
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                return;
            }
            try {
                while (($line = fgets($fp)) !== false) {
                    $line = rtrim($line, "\r\n");
                    if ($line !== '') {
                        yield $line;
                    }
                }
            } finally {
                fclose($fp);
            }
        })();
    }

    /** Start writing a list; nothing is visible until `commit()`. */
    public function writer(string $kind, string $key): CacheWriter
    {
        return new CacheWriter($this->path($kind, $key, 'jsonl', create: true));
    }

    public function forget(string $kind, string $key): void
    {
        foreach (['json', 'jsonl'] as $ext) {
            $path = $this->path($kind, $key, $ext);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function fresh(string $path, ?float $ttl): bool
    {
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        return $mtime !== false && (time() - $mtime) <= ($ttl ?? $this->ttl);
    }

    private function path(string $kind, string $key, string $ext, bool $create = false): ?string
    {
        if ($this->dir === null) {
            return null;
        }
        $dir = rtrim($this->dir, '/') . '/' . preg_replace('/[^a-z0-9_-]+/i', '_', $kind);
        if ($create && !is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return null;
        }
        return $dir . '/' . sha1($key) . '.' . $ext;
    }
}
