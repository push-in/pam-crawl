<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/**
 * Common Crawl URL index (crawl4ai `_from_cc`): resolves the newest index via
 * collinfo.json (cached 7 days), streams `*.domain/*` captures as JSON lines,
 * retries 503s after 1, 3 and 7 seconds and caches the full URL list.
 */
final class CommonCrawl
{
    public const string COLLINFO_URL = 'https://index.commoncrawl.org/collinfo.json';
    /** crawl4ai retries 503 after 1, 3 and 7 s; gateway errors (502/504) are just as transient */
    private const array RETRY_DELAYS = [1, 3, 7];

    private ?string $index = null;

    public function __construct(
        private readonly HeadFetcher $http,
        private readonly SeedCache $cache,
        private readonly float $timeout = 300.0,
    ) {
    }

    /** Newest index id, e.g. "CC-MAIN-2026-43". */
    public function latestIndex(bool $force = false): string
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $cached = $force ? null : $this->cache->get('cc', 'collinfo', 7 * 86400.0);
        if (is_string($cached['id'] ?? null)) {
            return $this->index = $cached['id'];
        }
        $reply = $this->http->one(Probe::get(self::COLLINFO_URL, 2 * 1024 * 1024, timeout: 15.0));
        if (!$reply->ok()) {
            throw new \RuntimeException('Common Crawl collinfo failed: ' . ($reply->error ?? 'HTTP ' . $reply->status));
        }
        $list = json_decode($reply->body, true);
        $first = is_array($list) ? ($list[0] ?? null) : null;
        $id = is_array($first) ? ($first['id'] ?? null) : null;
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('Common Crawl collinfo: unexpected payload');
        }
        $this->cache->put('cc', 'collinfo', ['id' => $id]);
        return $this->index = $id;
    }

    /**
     * Every captured URL under the domain (sub-domains included), lazily. With a path
     * ("docs.example.com/guide/") it becomes a prefix query, which is far cheaper.
     * @return \Generator<int, string>
     */
    public function urls(string $domain, bool $force = false, int $max = PHP_INT_MAX): \Generator
    {
        $raw = ltrim(explode('?', explode('#', (string) preg_replace('#^https?://#i', '', $domain), 2)[0], 2)[0], '.');
        $index = $this->latestIndex();
        $key = $index . '_' . preg_replace('#[/?\#]+#', '_', $raw);
        $cached = $force ? null : $this->cache->lines('cc', $key);
        if ($cached !== null) {
            $n = 0;
            foreach ($cached as $url) {
                if (++$n > $max) {
                    return;
                }
                yield $url;
            }
            return;
        }

        $glob = str_contains($raw, '/') ? rtrim($raw, '*') . '*' : '*.' . $raw . '/*';
        $endpoint = 'https://index.commoncrawl.org/' . $index . '-index?url=' . str_replace('%2A', '*', rawurlencode($glob)) . '&output=json';
        foreach ([...self::RETRY_DELAYS, -1] as $delay) {
            $writer = $this->cache->writer('cc', $key);
            $n = 0;
            $complete = false;
            try {
                foreach (LineStream::open($endpoint, maxTime: $this->timeout) as $line) {
                    $url = self::parseRecord($line);
                    if ($url === null) {
                        continue;
                    }
                    $writer->write($url);
                    yield $url;
                    if (++$n >= $max) {
                        return; // partial list: not committed
                    }
                }
                $complete = true;
            } catch (\RuntimeException $e) {
                if ($e->getCode() === 404) {
                    $complete = true; // "No Captures found"
                } elseif (in_array($e->getCode(), [502, 503, 504], true) && $delay > 0 && $n === 0) {
                    $writer->abort();
                    sleep($delay);
                    continue;
                } else {
                    throw $e;
                }
            } finally {
                if ($complete) {
                    $writer->commit();
                } else {
                    $writer->abort();
                }
            }
            return;
        }
    }

    /** One CDX JSON line => URL (null for junk lines). */
    public static function parseRecord(string $line): ?string
    {
        $record = json_decode($line, true);
        $url = is_array($record) ? ($record['url'] ?? null) : null;
        return is_string($url) && $url !== '' ? $url : null;
    }
}
