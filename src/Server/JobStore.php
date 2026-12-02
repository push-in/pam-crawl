<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/**
 * Bounded, file-backed job store shared by every PAM worker process.
 * One JSON file per job, written atomically; expired jobs (TTL) are pruned and
 * the oldest finished jobs are evicted once `maxJobs` is reached.
 */
final class JobStore
{
    public const string PROCESSING = 'processing';
    public const string COMPLETED = 'completed';
    public const string FAILED = 'failed';

    private readonly string $dir;

    public function __construct(
        string $dir,
        public readonly int $ttl = 3600,
        public readonly int $maxJobs = 500,
        public readonly int $maxRunning = 4,
        public readonly int $maxResultBytes = 32 * 1024 * 1024,
        public readonly int $runTimeout = 900,
    ) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create job directory {$dir}.");
        }
        $this->dir = rtrim($dir, '/');
    }

    public static function fromEnv(string $stateDir): self
    {
        $int = static fn (string $name, int $default): int => is_numeric(getenv($name)) ? max(1, (int) getenv($name)) : $default;
        return new self(
            $stateDir . '/jobs',
            ttl: $int('CRAWL_JOB_TTL', 3600),
            maxJobs: $int('CRAWL_MAX_JOBS', 500),
            maxRunning: $int('CRAWL_MAX_RUNNING_JOBS', 4),
            maxResultBytes: $int('CRAWL_MAX_JOB_BYTES', 32 * 1024 * 1024),
            runTimeout: $int('CRAWL_JOB_TIMEOUT', 900),
        );
    }

    /**
     * @param list<string> $urls
     * @param array<string, mixed> $payload what the runner needs
     * @return array{task_id: string, type: string, status: string, created_at: string, created: float, url: string|list<string>, payload: array<string, mixed>, result: null, error: null}
     */
    public function create(string $type, array $urls, array $payload): array
    {
        $this->prune();
        if ($this->running() >= $this->maxRunning) {
            throw new Busy('Too many jobs in progress, retry later.');
        }
        $id = $type . '_' . bin2hex(random_bytes(6));
        $job = [
            'task_id' => $id,
            'type' => $type,
            'status' => self::PROCESSING,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'created' => microtime(true),
            'url' => count($urls) === 1 ? $urls[0] : $urls,
            'payload' => $payload,
            'result' => null,
            'error' => null,
        ];
        $this->write($job);
        return $job;
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        if (preg_match('/^[a-z]+_[0-9a-f]{12}$/', $id) !== 1) {
            return null;
        }
        $file = $this->path($id);
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $job = json_decode($raw, true);
        if (!is_array($job)) {
            return null;
        }
        if ($job['status'] === self::PROCESSING && microtime(true) - self::seconds($job['created'] ?? null) > $this->runTimeout) {
            $job = $this->finish($id, self::FAILED, null, 'Job timed out or its worker died.') ?? $job;
        }
        if (microtime(true) - self::seconds($job['finished'] ?? $job['created'] ?? null) > $this->ttl) {
            @unlink($file);
            return null;
        }
        return $job;
    }

    /** @return array<string, mixed>|null */
    public function finish(string $id, string $status, mixed $result, ?string $error = null): ?array
    {
        $job = $this->get($id);
        if ($job === null) {
            return null;
        }
        $job['status'] = $status;
        $job['finished'] = microtime(true);
        $job['result'] = $result;
        $job['error'] = $error;
        $job['payload'] = null; // not needed anymore
        try {
            $bytes = strlen(json_encode($job, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            $bytes = PHP_INT_MAX;
        }
        if ($bytes > $this->maxResultBytes) {
            $job['status'] = self::FAILED;
            $job['result'] = null;
            $job['error'] = "Result exceeds {$this->maxResultBytes} bytes; use /crawl/stream or fewer pages.";
        }
        $this->write($job);
        return $job;
    }

    public function running(): int
    {
        $n = 0;
        foreach ($this->files() as $file) {
            $raw = @file_get_contents($file, length: 512);
            $n += $raw !== false && str_contains($raw, '"status":"processing"') ? 1 : 0;
        }
        return $n;
    }

    /** Removes expired jobs and evicts the oldest ones above the cap. */
    public function prune(): int
    {
        $files = [];
        $removed = 0;
        $now = time();
        foreach ($this->files() as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false) {
                continue;
            }
            if ($now - $mtime > $this->ttl + $this->runTimeout) {
                $removed += @unlink($file) ? 1 : 0;
                continue;
            }
            $files[$file] = $mtime;
        }
        if (count($files) >= $this->maxJobs) {
            asort($files);
            foreach (array_slice(array_keys($files), 0, count($files) - $this->maxJobs + 1) as $file) {
                $removed += @unlink($file) ? 1 : 0;
            }
        }
        return $removed;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @param array<string, mixed> $job */
    private function write(array $job): void
    {
        // status first so running() can peek at the head of the file
        $job = ['status' => $job['status']] + $job;
        $id = $job['task_id'] ?? null;
        if (!is_string($id)) {
            throw new \LogicException('Job state has no task_id.');
        }
        $file = $this->path($id);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) === false) {
            throw new \RuntimeException('Cannot write job state.');
        }
        rename($tmp, $file);
    }

    private static function seconds(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id . '.json';
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->dir . '/*.json') ?: [];
    }
}
