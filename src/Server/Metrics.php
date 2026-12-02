<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

use Pam\Crawl\Page;

/**
 * Prometheus metrics aggregated across PAM worker processes: each request
 * accumulates in memory and merges once into a small flock()-guarded file.
 */
final class Metrics
{
    public const array BUCKETS = [0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0, 30.0];

    private const array HELP = [
        'crawl_http_requests_total' => ['counter', 'HTTP requests served, by route and status.'],
        'crawl_pages_total' => ['counter', 'Pages fetched.'],
        'crawl_page_errors_total' => ['counter', 'Pages that failed (network, HTTP >= 400, anti-bot).'],
        'crawl_bytes_total' => ['counter', 'Response body bytes received.'],
        'crawl_cache_hits_total' => ['counter', 'Pages served from the HTTP cache.'],
        'crawl_jobs_total' => ['counter', 'Async jobs by final status.'],
        'crawl_page_latency_seconds' => ['histogram', 'Page fetch latency.'],
        'crawl_request_duration_seconds' => ['histogram', 'HTTP request handling time.'],
    ];

    /** @var array<string, float> */
    private array $pending = [];

    public function __construct(private readonly ?string $file = null)
    {
    }

    /** @param array<string, string> $labels */
    public function inc(string $name, array $labels = [], float $by = 1.0): void
    {
        $key = $name . self::labels($labels);
        $this->pending[$key] = ($this->pending[$key] ?? 0.0) + $by;
    }

    public function observe(string $name, float $seconds): void
    {
        foreach (self::BUCKETS as $le) {
            if ($seconds <= $le) {
                $this->inc($name . '_bucket', ['le' => (string) $le]);
            }
        }
        $this->inc($name . '_bucket', ['le' => '+Inf']);
        $this->inc($name . '_sum', [], $seconds);
        $this->inc($name . '_count');
    }

    public function page(Page $page): void
    {
        $this->inc('crawl_pages_total');
        $this->inc('crawl_bytes_total', [], (float) strlen($page->html));
        if (!$page->ok) {
            $this->inc('crawl_page_errors_total');
        }
        if ($page->fromCache) {
            $this->inc('crawl_cache_hits_total');
        }
        $this->observe('crawl_page_latency_seconds', $page->elapsed);
    }

    /** Merges pending samples into the shared file. */
    public function flush(): void
    {
        if ($this->pending === [] || $this->file === null) {
            return;
        }
        $fh = @fopen($this->file, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $state = json_decode((string) stream_get_contents($fh), true);
            $state = is_array($state) ? $state : [];
            foreach ($this->pending as $key => $value) {
                $prev = $state[$key] ?? 0;
                $state[$key] = (is_numeric($prev) ? (float) $prev : 0.0) + $value;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($state, JSON_UNESCAPED_SLASHES) ?: '{}');
            fflush($fh);
            $this->pending = [];
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** @return array<string, float> */
    public function snapshot(): array
    {
        $this->flush();
        $state = $this->pending;
        if ($this->file !== null) {
            $raw = @file_get_contents($this->file);
            $decoded = $raw === false ? null : json_decode($raw, true);
            $state = [];
            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                if (is_numeric($value)) {
                    $state[(string) $key] = (float) $value;
                }
            }
        }
        ksort($state);
        return $state;
    }

    /**
     * JSON view for the dashboard: totals, per-route / per-status counts, latency
     * averages and percentile estimates from the histogram buckets.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $state = $this->snapshot();
        $routes = [];
        $statuses = [];
        $jobs = [];
        foreach ($state as $key => $value) {
            if (preg_match('/^crawl_http_requests_total\{route="([^"]*)",status="([^"]*)"\}$/', $key, $m) === 1) {
                $routes[$m[1]] = ($routes[$m[1]] ?? 0) + (int) $value;
                $statuses[$m[2]] = ($statuses[$m[2]] ?? 0) + (int) $value;
            } elseif (preg_match('/^crawl_jobs_total\{status="([^"]*)"\}$/', $key, $m) === 1) {
                $jobs[$m[1]] = (int) $value;
            }
        }
        arsort($routes);
        ksort($statuses);
        return [
            'requests' => array_sum($routes),
            'routes' => $routes,
            'statuses' => $statuses,
            'pages' => (int) ($state['crawl_pages_total'] ?? 0),
            'page_errors' => (int) ($state['crawl_page_errors_total'] ?? 0),
            'bytes' => (int) ($state['crawl_bytes_total'] ?? 0),
            'cache_hits' => (int) ($state['crawl_cache_hits_total'] ?? 0),
            'jobs' => $jobs,
            'request_seconds' => self::histogram($state, 'crawl_request_duration_seconds'),
            'page_seconds' => self::histogram($state, 'crawl_page_latency_seconds'),
        ];
    }

    /**
     * @param array<string, float> $state
     * @return array{count: int, avg: float, p50: ?float, p95: ?float}
     */
    private static function histogram(array $state, string $name): array
    {
        $count = (int) ($state[$name . '_count'] ?? 0);
        $sum = (float) ($state[$name . '_sum'] ?? 0.0);
        $quantile = static function (float $q) use ($state, $name, $count): ?float {
            if ($count === 0) {
                return null;
            }
            foreach (self::BUCKETS as $le) {
                if (($state[$name . '_bucket{le="' . $le . '"}'] ?? 0.0) >= $q * $count) {
                    return $le;
                }
            }
            return null; // above the last bucket
        };
        return ['count' => $count, 'avg' => $count > 0 ? round($sum / $count, 4) : 0.0, 'p50' => $quantile(0.5), 'p95' => $quantile(0.95)];
    }

    /** Prometheus text exposition format 0.0.4. */
    public function render(): string
    {
        $state = $this->snapshot();
        $out = [];
        foreach (self::HELP as $name => [$type, $help]) {
            $out[] = "# HELP {$name} {$help}";
            $out[] = "# TYPE {$name} {$type}";
            $series = array_filter($state, static fn (string $k): bool => preg_match('/^' . preg_quote($name, '/') . '(_bucket|_sum|_count)?(\{|$)/', $k) === 1, ARRAY_FILTER_USE_KEY);
            if ($series === [] && $type === 'counter') {
                $out[] = "{$name} 0";
            }
            if ($type === 'histogram') {
                uksort($series, self::histogramOrder(...));
            }
            foreach ($series as $key => $value) {
                $out[] = $key . ' ' . self::number((float) $value);
            }
        }
        return implode("\n", $out) . "\n";
    }

    /** @param array<string, string> $labels */
    private static function labels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }
        $parts = [];
        foreach ($labels as $k => $v) {
            $parts[] = $k . '="' . addcslashes($v, "\\\"\n") . '"';
        }
        return '{' . implode(',', $parts) . '}';
    }

    private static function histogramOrder(string $a, string $b): int
    {
        $rank = static function (string $k): array {
            if (preg_match('/_bucket\{le="([^"]+)"\}/', $k, $m) === 1) {
                return [0, $m[1] === '+Inf' ? INF : (float) $m[1]];
            }
            return [str_contains($k, '_sum') ? 1 : 2, 0.0];
        };
        return $rank($a) <=> $rank($b);
    }

    private static function number(float $v): string
    {
        return floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : rtrim(rtrim(sprintf('%.6f', $v), '0'), '.');
    }
}
