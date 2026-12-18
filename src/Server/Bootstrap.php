<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\Value;
use Pam\Crawl\Mcp\Server as McpServer;

/**
 * Wires the HTTP API from environment variables and binds it to the PAM
 * runtime's built-in HTTP server (`Pam\Http\Server`, no framework needed).
 *
 *   CRAWL_HOST / CRAWL_PORT      bind address (127.0.0.1:11235, crawl4ai's port)
 *   CRAWL_API_TOKEN              require "Authorization: Bearer <token>" (needed to bind a
 *                                non-loopback address, unless CRAWL_ALLOW_NO_TOKEN=1)
 *   CRAWL_ALLOWED_HOSTS          extra Host names to answer under (loopback names always; `*` = any)
 *   CRAWL_ALLOWED_ORIGINS        browser origins allowed to call the API (none by default)
 *   CRAWL_STATE_DIR              job + metrics state shared by workers
 *   CRAWL_ALLOW_PRIVATE=1        allow private/loopback targets (SSRF guard off)
 *   CRAWL_CACHE=path|1           persistent HTTP cache for all requests
 *   CRAWL_MAX_URLS/PAGES/DEPTH/CONCURRENCY/BODY, CRAWL_DEADLINE (s), CRAWL_JOB_TTL...
 *   CRAWL_MCP=0                  disable MCP; CRAWL_MCP_SSE_TTL / CRAWL_MCP_MAX_SESSIONS bound /mcp/sse
 */
final class Bootstrap
{
    public static function stateDir(): string
    {
        $dir = getenv('CRAWL_STATE_DIR');
        if (is_string($dir) && $dir !== '') {
            return rtrim($dir, '/');
        }
        $uid = function_exists('posix_getuid') ? posix_getuid() : 0;
        return sys_get_temp_dir() . '/pam-crawl-' . $uid;
    }

    public static function service(): Service
    {
        return Service::fromEnv();
    }

    public static function jobs(?Service $service = null, ?Metrics $metrics = null): Jobs
    {
        $state = self::stateDir();
        $metrics ??= self::metrics();
        if ($service === null) {
            $service = self::service();
            $service->observer = $metrics->page(...);
        }
        return new Jobs(JobStore::fromEnv($state), $service, $metrics, stateDir: $state);
    }

    public static function metrics(): Metrics
    {
        $state = self::stateDir();
        if (!is_dir($state)) {
            @mkdir($state, 0700, true);
        }
        return new Metrics($state . '/metrics.json');
    }

    public static function app(): App
    {
        $service = self::service();
        $metrics = self::metrics();
        $service->observer = $metrics->page(...);
        $token = getenv('CRAWL_API_TOKEN');
        return new App(
            $service,
            self::jobs($service, $metrics),
            $metrics,
            is_string($token) && $token !== '' ? $token : null,
            getenv('CRAWL_MCP') === '0' ? null : new McpServer($service),
            sessions: getenv('CRAWL_MCP') === '0' ? null : McpSessions::fromEnv(self::stateDir()),
            browser: BrowserGuard::fromEnv(),
        );
    }

    /**
     * Refuses to listen on a non-loopback address without CRAWL_API_TOKEN:
     * anyone who reaches the port could crawl from this machine and spend its
     * LLM keys. CRAWL_ALLOW_NO_TOKEN=1 opts out (a container whose port is
     * published on the host's loopback only, as docker-compose.yml does).
     */
    public static function assertTokenForBind(string $host): void
    {
        $token = getenv('CRAWL_API_TOKEN');
        if ((is_string($token) && $token !== '') || getenv('CRAWL_ALLOW_NO_TOKEN') === '1' || self::loopback($host)) {
            return;
        }
        throw new \RuntimeException("Refusing to listen on {$host} without CRAWL_API_TOKEN: set a token (or --token), "
            . 'bind 127.0.0.1, or set CRAWL_ALLOW_NO_TOKEN=1 when only the host can reach the port.');
    }

    public static function loopback(string $host): bool
    {
        $host = strtolower(trim($host, " []"));
        if ($host === 'localhost' || $host === '::1') {
            return true;
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.');
    }

    public static function onPam(): bool
    {
        return class_exists(\Pam\Http\Server::class);
    }

    /**
     * Plain-PHP fallback (PHP-FPM, `php -S`, any front controller): handles the
     * current request from the SAPI globals and emits the reply.
     */
    public static function handleGlobals(?App $app = null): void
    {
        static $shared = null;
        $app ??= $shared ??= self::app();
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = Value::text($value);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', (string) $key))] = Value::text($value);
            }
        }
        $max = Service::fromEnv()->limits->maxBodyBytes;
        $body = (string) file_get_contents('php://input', length: max(0, $max + 1));
        $uri = Value::text($_SERVER['REQUEST_URI'] ?? '/');
        $reply = $app->handle(new HttpRequest(
            Value::text($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) (parse_url($uri, PHP_URL_PATH) ?: '/'),
            $_GET,
            $headers,
            $body,
        ));
        http_response_code($reply->status);
        foreach ($reply->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (is_string($reply->body)) {
            echo $reply->body;
            return;
        }
        set_time_limit(0);
        foreach ($reply->body as $chunk) {
            echo $chunk;
            @ob_flush();
            flush();
        }
    }

    /** Blocks serving HTTP on the PAM runtime (persistent workers). */
    public static function serve(?string $host = null, ?int $port = null): void
    {
        if (!self::onPam()) {
            throw new \RuntimeException('The persistent server needs the PAM runtime; on plain PHP use `php -S host:port server.php` or PHP-FPM with server.php as front controller.');
        }
        $host ??= getenv('CRAWL_HOST') ?: '127.0.0.1';
        $port ??= (int) (getenv('CRAWL_PORT') ?: getenv('PAM_PORT') ?: 11235);
        self::assertTokenForBind($host);
        $app = self::app();
        $limits = Service::fromEnv()->limits;
        \Pam\Http\Server::create(static function (\Pam\Http\Request $request, \Pam\Http\Response $response) use ($app): \Pam\Http\Response {
            $headers = [];
            foreach ($request->headers() as $name => $values) {
                $headers[strtolower((string) $name)] = implode(', ', (array) $values);
            }
            $reply = $app->handle(new HttpRequest($request->method, $request->path, $request->query(), $headers, $request->body()));
            $response->status($reply->status);
            foreach ($reply->headers as $name => $value) {
                $response->header($name, $value);
            }
            if (is_string($reply->body)) {
                return $response->send($reply->body);
            }
            return $response->stream($reply->body, $reply->headers['content-type'] ?? 'application/octet-stream');
        })->listen($port, $host, [
            'maxBodyBytes' => $limits->maxBodyBytes,
            // the runtime's timeout covers whole responses: an MCP SSE stream lives up to CRAWL_MCP_SSE_TTL
            'requestTimeoutMs' => (int) (max($limits->deadline + 30, getenv('CRAWL_MCP') === '0' ? 0 : McpSessions::fromEnv(self::stateDir())->ttl + 15) * 1000),
            'bodyReadTimeoutMs' => 30_000,
            // the runtime's own metrics move aside so GET /metrics serves the crawler's (crawl4ai parity)
            'metricsPath' => '/_pam/metrics',
        ]);
    }
}
