<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

use Pam\Crawl\Options;
use Pam\Crawl\Seed\Head;
use Pam\Crawl\Seed\HeadFetcher;
use Pam\Crawl\Seed\Probe;

/**
 * Bounded LRU of parsed `<head>`s shared by head-based URL filters (SeoFilter,
 * ContentRelevanceFilter). `UrlFilter::accepts()` is synchronous, so a miss
 * costs one blocking head peek (default 3 s timeout, ~0.1-0.5 s typical); call
 * `prefetch()` with a batch of URLs first to fetch them concurrently instead.
 * Failures are cached too, so an unreachable URL is only tried once.
 *
 * `shared()` uses a plain fetcher with no URL guard. A crawl binds the filters it
 * runs to `forOptions()` instead (see NetworkFilter), so the head peeks of a
 * guarded crawl go through its guard.
 */
final class HeadCache
{
    private static ?self $shared = null;

    /** @var array<string, Head|false> insertion order = recency */
    private array $entries = [];
    private readonly HeadFetcher $http;

    public function __construct(private readonly int $capacity = 2048, ?HeadFetcher $http = null)
    {
        $this->http = $http ?? new HeadFetcher(concurrency: 10, hitsPerSecond: null, timeout: 3.0, connectTimeout: 3.0, perHost: 6);
    }

    /** A cache whose peeks use the crawl's transport: URL guard (pinned, redirects checked per hop), curl options, proxies. */
    public static function forOptions(Options $options, int $capacity = 2048): self
    {
        return new self($capacity, HeadFetcher::fromOptions($options, concurrency: 10, timeout: 3.0));
    }

    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /** Head of the URL (fetched now on a miss), or null when it cannot be fetched. */
    public function get(string $url): ?Head
    {
        $known = $this->peek($url);
        if ($known !== null) {
            return $known === false ? null : $known;
        }
        $this->prefetch([$url]);
        $known = $this->peek($url);
        return $known instanceof Head ? $known : null;
    }

    /** Cached value only: Head, false for a known failure, null when unknown. */
    public function peek(string $url): Head|false|null
    {
        if (!array_key_exists($url, $this->entries)) {
            return null;
        }
        $value = $this->entries[$url];
        unset($this->entries[$url]);
        $this->entries[$url] = $value;
        return $value;
    }

    /**
     * Fetch the heads of URLs not cached yet, concurrently.
     * @param iterable<string> $urls
     * @return int heads fetched
     */
    public function prefetch(iterable $urls): int
    {
        $todo = (function () use ($urls): \Generator {
            $queued = [];
            foreach ($urls as $url) {
                if (!array_key_exists($url, $this->entries) && !isset($queued[$url])) {
                    $queued[$url] = true;
                    yield Probe::head($url);
                }
            }
        })();
        $n = 0;
        foreach ($this->http->run($todo) as $r) {
            $type = strtolower($r->header('content-type') ?? '');
            $ok = $r->ok() && ($type === '' || str_contains($type, 'html'));
            $this->put($r->probe->url, $ok ? Head::parse($r->body) : false);
            ++$n;
        }
        return $n;
    }

    public function put(string $url, Head|false $head): void
    {
        unset($this->entries[$url]);
        $this->entries[$url] = $head;
        if (count($this->entries) > $this->capacity) {
            $this->entries = array_slice($this->entries, (int) ($this->capacity / 4), null, true);
        }
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function clear(): void
    {
        $this->entries = [];
    }
}
