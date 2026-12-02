<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Real HTTP: server.php under `php -S` (4 workers) on 127.0.0.1 and a free high port,
 * plus a local webhook receiver. Covers webhook delivery of /crawl/job and the
 * MCP HTTP+SSE transport. Both servers are stopped by their exact process handles.
 */
final class ServerEndToEndTest extends TestCase
{
    /** @var list<resource> */
    private array $procs = [];
    private string $dir;

    protected function setUp(): void
    {
        if (self::php() === null || !function_exists('curl_init')) {
            self::markTestSkipped('php CLI with the built-in server and curl needed');
        }
        $this->dir = sys_get_temp_dir() . '/pam-crawl-e2e-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            proc_terminate($proc); // the exact php -S processes this test started
            proc_close($proc);
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testWebhookDeliveryAndMcpSse(): void
    {
        $receiver = $this->serve(dirname(__DIR__) . '/fixtures/webhook-receiver.php', ['RECEIVER_LOG' => $this->dir . '/hooks.jsonl']);
        $api = $this->serve(dirname(__DIR__, 2) . '/server.php', [
            'CRAWL_STATE_DIR' => $this->dir . '/state',
            'CRAWL_ALLOW_PRIVATE' => '1', // private webhook/crawl targets for this test only
            'PHP_CLI_SERVER_WORKERS' => '4', // the SSE stream holds one worker
        ]);
        $page = $receiver . '/page.html';

        // --- webhook: POST /crawl/job, the receiver gets crawl4ai's payload with the data
        [$status, $body] = self::http('POST', $api . '/crawl/job', json_encode(['urls' => [$page], 'webhook_config' => [
            'webhook_url' => $receiver . '/hook', 'webhook_data_in_payload' => true, 'webhook_headers' => ['X-Test' => 'e2e'],
        ]], JSON_THROW_ON_ERROR));
        self::assertSame(202, $status, $body);
        $job = json_decode($body, true);
        self::assertIsArray($job);
        $hook = null;
        for ($i = 0; $i < 150 && $hook === null; ++$i) {
            usleep(100_000);
            $line = @file_get_contents($this->dir . '/hooks.jsonl');
            $hook = $line ? json_decode(trim($line), true) : null;
        }
        self::assertIsArray($hook, 'webhook not delivered; server log: ' . @file_get_contents($this->dir . '/server.php.log') . ' jobs: ' . implode(' ', array_map('file_get_contents', glob($this->dir . '/state/jobs/*.json') ?: [])));
        self::assertSame('/hook', $hook['path']);
        self::assertSame('e2e', $hook['headers']['X-Test'] ?? null);
        $payload = json_decode((string) $hook['body'], true);
        self::assertIsArray($payload);
        self::assertSame($job['task_id'], $payload['task_id']);
        self::assertSame('completed', $payload['status']);
        self::assertStringContainsString('End to end page', (string) json_encode($payload['data']));

        // --- MCP over SSE: endpoint event, POSTs answered on the stream
        $events = '';
        $curl = curl_init($api . '/mcp/sse');
        $multi = curl_multi_init();
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$events): int {
            $events .= $chunk;
            return strlen($chunk);
        }, CURLOPT_TIMEOUT => 30]);
        curl_multi_add_handle($multi, $curl);
        $pump = static function (float $seconds, callable $until) use ($multi): void {
            $deadline = microtime(true) + $seconds;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
            } while (!$until() && microtime(true) < $deadline);
        };
        $pump(10, static function () use (&$events): bool {
            return str_contains($events, 'session_id=');
        });
        self::assertSame(1, preg_match('#event: endpoint\ndata: (/mcp/messages/\?session_id=[0-9a-f]{32})#', $events, $m), $events);
        $endpoint = $api . $m[1];
        self::assertSame(202, self::http('POST', $endpoint, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05"}}')[0]);
        self::assertSame(202, self::http('POST', $endpoint, '{"jsonrpc":"2.0","method":"notifications/initialized"}')[0]);
        self::assertSame(202, self::http('POST', $endpoint, json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'md', 'arguments' => ['url' => $page, 'f' => 'raw']]], JSON_THROW_ON_ERROR))[0]);
        $pump(10, static function () use (&$events): bool {
            return substr_count($events, 'event: message') >= 2;
        });
        curl_multi_remove_handle($multi, $curl);
        curl_multi_close($multi);
        preg_match_all('/^data: (\{.*\})$/m', $events, $all);
        $byId = array_column(array_map(static fn (string $j): mixed => json_decode($j, true), $all[1]), null, 'id');
        self::assertSame('2024-11-05', $byId[1]['result']['protocolVersion'] ?? null);
        self::assertStringContainsString('End to end page', (string) ($byId[2]['result']['content'][0]['text'] ?? ''));
        self::assertSame(404, self::http('POST', $api . '/mcp/messages/?session_id=' . str_repeat('0', 32), '{}')[0]);
    }

    /**
     * Starts `php -S 127.0.0.1:<free port> <router>`; returns its base URL.
     * @param array<string, string> $env
     */
    private function serve(string $router, array $env): string
    {
        $port = self::freePort();
        $base = array_filter(getenv(), static fn (string $k): bool => !in_array($k, ['PHPRC', 'PHP_INI_SCAN_DIR', 'PHP_CLI_SERVER_WORKERS'], true) && !str_starts_with($k, 'PAM_'), ARRAY_FILTER_USE_KEY);
        // the API needs PHP 8.5: under PAM run it as a PAM server; a stock `php -S` serves the receiver
        $command = basename($router) === 'server.php' && \Pam\Crawl\Server\Bootstrap::onPam()
            ? [PHP_BINARY, $router]
            : [(string) self::php(), '-S', '127.0.0.1:' . $port, $router];
        $env += ['CRAWL_HOST' => '127.0.0.1', 'CRAWL_PORT' => (string) $port];
        if ($command[0] === PHP_BINARY) {
            $base = getenv(); // PAM needs its own PAM_* variables (extension profile, home)
        }
        $log = $this->dir . '/' . basename($router) . '.log';
        $proc = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname($router), $env + $base);
        self::assertIsResource($proc);
        $this->procs[] = $proc;
        for ($i = 0; $i < 100; ++$i) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return 'http://127.0.0.1:' . $port;
            }
            usleep(50_000);
        }
        self::fail("php -S {$router} did not start");
    }

    /** @return array{int, string} */
    private static function http(string $method, string $url, string $body = ''): array
    {
        $h = curl_init($url);
        self::assertNotFalse($h);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['content-type: application/json']]);
        $out = curl_exec($h);
        return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), is_string($out) ? $out : ''];
    }

    private static function php(): ?string
    {
        // under the PAM runtime PHP_BINARY is pam (which has no -S): use a stock php from PATH
        if (str_starts_with(basename(PHP_BINARY), 'php') && !\Pam\Crawl\Server\Bootstrap::onPam()) {
            return PHP_BINARY;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && !str_contains($dir, '/pam/') && !str_contains($dir, '.pam') && is_file($dir . '/php') && is_executable($dir . '/php')) {
                return $dir . '/php';
            }
        }
        return null;
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
