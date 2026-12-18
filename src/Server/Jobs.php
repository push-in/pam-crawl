<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

use Pam\Crawl\Api\Integrations;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Api\Value;

/**
 * Async jobs (crawl4ai /crawl/job and /llm/job). Work runs in a detached
 * `pam bin/crawl __job <id>` process so it survives the HTTP request and never
 * blocks a server worker; state lives in the shared JobStore.
 */
final class Jobs
{
    /** @var \Closure(string): void */
    private readonly \Closure $launcher;

    /** @param (\Closure(string): void)|null $launcher starts the job (default: detached process) */
    public function __construct(
        public readonly JobStore $store,
        private readonly Service $service,
        private readonly Metrics $metrics,
        ?\Closure $launcher = null,
        private readonly ?string $stateDir = null,
    ) {
        $this->launcher = $launcher ?? $this->detached(...);
    }

    /**
     * Validates a webhook_config block (crawl4ai WebhookConfig).
     * @return array{webhook_url: string, webhook_data_in_payload: bool, webhook_headers: array<string, string>}|null
     */
    public static function webhook(mixed $config, UrlGuard $guard): ?array
    {
        if ($config === null) {
            return null;
        }
        if (!is_array($config) || !is_string($config['webhook_url'] ?? null)) {
            throw new \InvalidArgumentException('webhook_config.webhook_url is required.');
        }
        $headers = Value::map($config['webhook_headers'] ?? [], 'webhook_headers');
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) !== 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                throw new \InvalidArgumentException('webhook_headers contains an invalid header.');
            }
        }
        return [
            'webhook_url' => $guard->check($config['webhook_url'], allowRaw: false),
            'webhook_data_in_payload' => Value::bool($config['webhook_data_in_payload'] ?? false),
            'webhook_headers' => $headers,
        ];
    }

    /**
     * @param list<string> $urls
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the new job
     */
    public function submit(string $type, array $urls, array $payload): array
    {
        $job = $this->store->create($type, $urls, $payload);
        try {
            ($this->launcher)($job['task_id']);
        } catch (\Throwable $e) {
            $this->store->finish($job['task_id'], JobStore::FAILED, null, 'Could not start job: ' . $e->getMessage());
            throw $e;
        }
        return $job;
    }

    /** Executes a job to completion (runs inside the detached process or a test launcher). */
    public function run(string $id): void
    {
        $job = $this->store->get($id);
        if ($job === null || $job['status'] !== JobStore::PROCESSING) {
            return;
        }
        $payload = (array) ($job['payload'] ?? []);
        try {
            $result = match ($job['type']) {
                'crawl' => $this->crawl($payload),
                'llm' => $this->llm($payload),
                default => throw new \InvalidArgumentException('Unknown job type ' . Value::text($job['type'] ?? null) . '.'),
            };
            $final = $this->store->finish($id, JobStore::COMPLETED, $result);
        } catch (\Throwable $e) {
            $final = $this->store->finish($id, JobStore::FAILED, null, $e->getMessage());
        }
        $this->metrics->inc('crawl_jobs_total', ['type' => Value::text($job['type'] ?? null), 'status' => Value::text($final['status'] ?? JobStore::FAILED)]);
        $this->metrics->flush();
        if ($final !== null && is_array($payload['webhook'] ?? null)) {
            $this->notify($payload['webhook'], $final);
        }
    }

    /**
     * Public view of a job (crawl4ai task status shape).
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function view(array $job, string $base): array
    {
        $prefix = $job['type'] === 'llm' ? '/llm/job/' : '/crawl/job/';
        $href = $base . $prefix . Value::text($job['task_id'] ?? null);
        $out = [
            'task_id' => $job['task_id'],
            'status' => $job['status'],
            'created_at' => $job['created_at'],
            'url' => $job['url'],
            '_links' => ['self' => ['href' => $href], 'refresh' => ['href' => $href]],
        ];
        if ($job['status'] === JobStore::COMPLETED) {
            $out['result'] = $job['result'];
        } elseif ($job['status'] === JobStore::FAILED) {
            $out['error'] = $job['error'];
        }
        return $out;
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private function crawl(array $payload): array
    {
        $start = microtime(true);
        $results = [];
        $urls = array_values(array_filter((array) ($payload['urls'] ?? []), is_string(...))); // validated at submit
        foreach ($this->service->crawl($urls, Value::assoc((array) ($payload['options'] ?? [])), (bool) ($payload['include_html'] ?? false)) as $row) {
            $results[] = $row;
        }
        return ['success' => true, 'results' => $results, 'server_processing_time_s' => round(microtime(true) - $start, 4), 'truncated' => $this->service->truncated];
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private function llm(array $payload): array
    {
        $url = Value::text($payload['url'] ?? null);
        $q = Value::text($payload['q'] ?? '');
        $schema = is_array($payload['schema'] ?? null) ? Value::assoc($payload['schema']) : null;
        if ($schema !== null) {
            return ['extracted_content' => Integrations::llmExtract($this->service->page($url), $q, $schema)];
        }
        return ['answer' => $this->service->ask($url, $q)];
    }

    /**
     * POSTs the crawl4ai webhook payload, retrying with exponential back-off.
     * @param array<mixed> $hook
     * @param array<string, mixed> $job
     */
    private function notify(array $hook, array $job): void
    {
        $payload = [
            'task_id' => $job['task_id'],
            'task_type' => $job['type'] === 'llm' ? 'llm_extraction' : 'crawl',
            'status' => $job['status'],
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'urls' => (array) $job['url'],
        ];
        if ($job['status'] === JobStore::FAILED) {
            $payload['error'] = $job['error'];
        } elseif ($hook['webhook_data_in_payload'] ?? false) {
            $payload['data'] = $job['result'];
        }
        $body = \Pam\Crawl\Api\Result::json($payload);
        $headers = ['Content-Type: application/json', 'User-Agent: pam-crawl/' . Service::VERSION];
        foreach ((array) ($hook['webhook_headers'] ?? []) as $k => $v) {
            $headers[] = $k . ': ' . Value::text($v);
        }
        $url = Value::text($hook['webhook_url'] ?? null);
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            try {
                $pin = $this->service->guard->pin($url); // resolved again on every attempt
            } catch (\InvalidArgumentException) {
                return; // the host now points somewhere the guard refuses
            }
            $h = curl_init($url);
            curl_setopt_array($h, array_replace([
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ], $this->service->guard->curlOptions(), $pin));
            curl_exec($h);
            $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            if ($status >= 200 && $status < 300) {
                return;
            }
            if ($status >= 400 && $status < 500 && $status !== 429) {
                return; // client error: retrying will not help
            }
            sleep(2 ** $attempt);
        }
    }

    /** PHP_BINARY can be '' at runtime; under FPM/CGI it is not a CLI binary. */
    private static function cliBinary(string $binary, string $sapi): string
    {
        return $binary !== '' && !str_contains($sapi, 'fpm') && !str_contains($sapi, 'cgi') ? $binary : 'php';
    }

    /** Starts `pam bin/crawl __job <id>` fully detached from the worker. */
    private function detached(string $id): void
    {
        $script = dirname(__DIR__, 2) . '/bin/crawl';
        // PHP_BINARY is pam under PAM, php under CLI/php -S; under FPM it is php-fpm, so use the CLI.
        $binary = getenv('CRAWL_PHP_BINARY') ?: self::cliBinary(PHP_BINARY, PHP_SAPI);
        $env = $this->stateDir !== null ? 'CRAWL_STATE_DIR=' . escapeshellarg($this->stateDir) . ' ' : '';
        $cmd = $env . 'nohup ' . escapeshellarg($binary) . ' ' . escapeshellarg($script) . ' __job ' . escapeshellarg($id) . ' >/dev/null 2>&1 &';
        $proc = proc_open(['/bin/sh', '-c', $cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($proc === false) {
            throw new \RuntimeException('proc_open failed.');
        }
        proc_close($proc); // the shell exits right after backgrounding the runner
    }
}
