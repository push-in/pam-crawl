<?php

declare(strict_types=1);

namespace Pam\Crawl;

/**
 * Crawl statistics collector (crawl4ai CrawlerMonitor, without a TUI).
 *   $stats = new Stats(); Crawl::urls($u)->onPage($stats)->each(...); echo $stats;
 * Latencies are kept in a fixed-size reservoir, so memory stays constant.
 */
final class Stats implements \JsonSerializable, \Stringable
{
    public int $pages = 0;
    public int $ok = 0;
    public int $failed = 0;
    public int $fromCache = 0;
    public int $bytes = 0;
    /** @var array<int, int> */
    public array $statuses = [];
    /** @var array<string, int> */
    public array $errors = [];
    /** @var array<string, int> */
    public array $hosts = [];
    /** @var array<int, float> reservoir sample (slots are overwritten in place) */
    private array $latencies = [];
    private readonly float $started;

    public function __construct(private readonly int $reservoir = 2048)
    {
        $this->started = microtime(true);
    }

    public function __invoke(Page $page): void
    {
        ++$this->pages;
        $page->ok ? ++$this->ok : ++$this->failed;
        $this->fromCache += $page->fromCache ? 1 : 0;
        $this->bytes += strlen($page->html);
        $this->statuses[$page->status] = ($this->statuses[$page->status] ?? 0) + 1;
        if (!$page->ok && $page->error !== null) {
            $reason = preg_replace('/\d{3,}/', 'N', $page->error) ?? $page->error;
            $this->errors[$reason] = ($this->errors[$reason] ?? 0) + 1;
        }
        $host = (string) parse_url($page->url, PHP_URL_HOST);
        if (count($this->hosts) < 1000 || isset($this->hosts[$host])) {
            $this->hosts[$host] = ($this->hosts[$host] ?? 0) + 1;
        }
        if (!$page->fromCache) {
            if (count($this->latencies) < $this->reservoir) {
                $this->latencies[] = $page->elapsed;
            } elseif (($slot = mt_rand(0, $this->pages - 1)) < $this->reservoir) {
                $this->latencies[$slot] = $page->elapsed;
            }
        }
    }

    public function elapsed(): float
    {
        return microtime(true) - $this->started;
    }

    public function rate(): float
    {
        $elapsed = $this->elapsed();
        return $elapsed > 0 ? $this->pages / $elapsed : 0.0;
    }

    public function percentile(float $p): float
    {
        if ($this->latencies === []) {
            return 0.0;
        }
        $sorted = $this->latencies;
        sort($sorted);
        return $sorted[(int) min(count($sorted) - 1, floor($p / 100 * count($sorted)))];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        arsort($this->errors);
        return [
            'pages' => $this->pages, 'ok' => $this->ok, 'failed' => $this->failed, 'from_cache' => $this->fromCache,
            'bytes' => $this->bytes, 'seconds' => round($this->elapsed(), 3), 'pages_per_sec' => round($this->rate(), 2),
            'latency_p50' => round($this->percentile(50), 4), 'latency_p95' => round($this->percentile(95), 4),
            'statuses' => $this->statuses, 'errors' => array_slice($this->errors, 0, 20, true),
        ];
    }

    public function __toString(): string
    {
        return sprintf('%d pages (%d ok, %d failed, %d cached) in %.1fs — %.1f pages/s, p50 %.0fms, p95 %.0fms, %.1f MB',
            $this->pages, $this->ok, $this->failed, $this->fromCache, $this->elapsed(), $this->rate(),
            $this->percentile(50) * 1000, $this->percentile(95) * 1000, $this->bytes / 1e6);
    }
}
