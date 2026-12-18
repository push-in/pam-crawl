<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

use Pam\Crawl\Api\Config;
use Pam\Crawl\Api\CrawlFailed;
use Pam\Crawl\Api\Docs;
use Pam\Crawl\Api\Integrations;
use Pam\Crawl\Api\Result;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\Unavailable;
use Pam\Crawl\Api\Value;
use Pam\Crawl\Mcp\Server as McpServer;

/**
 * HTTP API with crawl4ai-compatible request/response shapes. Pure: takes an
 * HttpRequest, returns an HttpReply; `server.php` binds it to the PAM runtime.
 */
final class App
{
    private const array ROUTES = [
        ['GET', '#^/$#', 'index'],
        ['GET', '#^/health$#', 'health'],
        ['GET', '#^/metrics$#', 'metrics'],
        ['GET', '#^/schema$#', 'schema'],
        ['POST', '#^/crawl$#', 'crawl'],
        ['POST', '#^/crawl/stream$#', 'stream'],
        ['POST', '#^/md$#', 'md'],
        ['POST', '#^/html$#', 'html'],
        ['POST', '#^/extract$#', 'extract'],
        ['POST', '#^/seed$#', 'seed'],
        ['POST', '#^/crawl/job$#', 'crawlJob'],
        ['GET', '#^/crawl/job/(?<id>[A-Za-z0-9_]+)$#', 'job'],
        ['POST', '#^/llm/job$#', 'llmJob'],
        ['GET', '#^/llm/job/(?<id>[A-Za-z0-9_]+)$#', 'job'],
        ['GET', '#^/llm/(?<url>.+)$#', 'llm'],
        ['POST', '#^/mcp/?$#', 'mcp'],
        ['GET', '#^/mcp/sse/?$#', 'mcpSse'],
        ['POST', '#^/mcp/messages/?$#', 'mcpMessage'],
        ['GET', '#^/mcp/ws/?$#', 'mcpWs'],
        ['GET', '#^/ask$#', 'ask'],
        ['POST', '#^/screenshot$#', 'screenshot'],
        ['POST', '#^/pdf$#', 'pdf'],
        ['POST', '#^/execute_js$#', 'executeJs'],
        ['GET', '#^/playground/?$#', 'playground'],
        ['GET', '#^/dashboard/?$#', 'dashboard'],
        ['GET', '#^/monitor/?$#', 'monitor'],
        ['GET', '#^/monitor/health$#', 'monitorHealth'],
    ];

    /** Routes reachable without the API token (static pages carry no data; they call the API with the token you enter). */
    private const array PUBLIC = ['health', 'playground', 'dashboard', 'monitor'];

    private const string UI_CSP = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    private readonly float $started;

    public function __construct(
        private readonly Service $service,
        private readonly Jobs $jobs,
        private readonly Metrics $metrics,
        private readonly ?string $token = null,
        private readonly ?McpServer $mcp = null,
        private readonly Docs $docs = new Docs(),
        /** queues of the legacy HTTP+SSE MCP transport (null = /mcp/sse disabled) */
        private readonly ?McpSessions $sessions = null,
        /** Host / Origin / fetch-metadata / JSON body checks against browser-driven requests */
        private readonly BrowserGuard $browser = new BrowserGuard(),
    ) {
        $this->started = microtime(true);
    }

    public function handle(HttpRequest $r): HttpReply
    {
        $start = microtime(true);
        [$route, $params, $allowed] = $this->match($r->method, $r->path);
        // a page in the browser cannot send the token: a request that carries it comes from a
        // client the operator gave it to, under whatever name or address it reaches the server by
        $refused = $this->bearerValid($r) ? null : ($this->browser->checkSource($r)
            ?? ($route !== null && !in_array($route, self::PUBLIC, true) ? $this->browser->checkSite($r) : null));
        try {
            $reply = match (true) {
                $refused !== null => $refused,
                $route === null && $allowed !== [] => (static function () use ($allowed): HttpReply {
                    $reply = HttpReply::error(405, 'Method not allowed.');
                    $reply->headers['allow'] = implode(', ', $allowed);
                    return $reply;
                })(),
                $route === null => HttpReply::error(404, 'Not found.'),
                !$this->authorized($r, $route) => $this->unauthorized(),
                strlen($r->body) > $this->service->limits->maxBodyBytes => HttpReply::error(413, 'Request body too large.'),
                ($unsupported = $this->browser->checkBody($r)) !== null => $unsupported,
                default => $this->{$route}($r, $params),
            };
        } catch (\JsonException $e) {
            $reply = HttpReply::error(400, 'Invalid JSON body: ' . $e->getMessage());
        } catch (\InvalidArgumentException | \TypeError | \ValueError $e) {
            $reply = HttpReply::error(400, $e->getMessage());
        } catch (Unavailable $e) {
            $reply = HttpReply::error(501, $e->getMessage());
        } catch (Busy $e) {
            $reply = HttpReply::error(429, $e->getMessage());
            $reply->headers['retry-after'] = '5';
        } catch (CrawlFailed $e) {
            $reply = HttpReply::error(502, 'Crawl failed: ' . $e->getMessage());
        } catch (\Pam\Crawl\Llm\LlmException $e) {
            $reply = HttpReply::error(502, 'LLM error: ' . $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[pam-crawl] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $reply = HttpReply::error(500, 'Internal server error.');
        }
        $this->metrics->inc('crawl_http_requests_total', ['route' => $route ?? 'none', 'status' => (string) $reply->status]);
        $this->metrics->observe('crawl_request_duration_seconds', microtime(true) - $start);
        if (is_string($reply->body)) {
            $this->metrics->flush();
        }
        return $reply;
    }

    /** @return array{?string, array<string, string>, list<string>} */
    private function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        $allowed = [];
        foreach (self::ROUTES as [$verb, $pattern, $name]) {
            if (preg_match($pattern, $path, $m) !== 1) {
                continue;
            }
            if ($verb === $method || ($method === 'HEAD' && $verb === 'GET')) {
                return [$name, array_filter($m, is_string(...), ARRAY_FILTER_USE_KEY), []];
            }
            $allowed[] = $verb;
        }
        return [null, [], array_values(array_unique($allowed))];
    }

    private function authorized(HttpRequest $r, string $route): bool
    {
        if ($this->token === null || $this->token === '' || in_array($route, self::PUBLIC, true)) {
            return true;
        }
        return $this->bearerValid($r);
    }

    /** The request carries the configured API token (false when no token is configured). */
    private function bearerValid(HttpRequest $r): bool
    {
        if ($this->token === null || $this->token === '') {
            return false;
        }
        $header = (string) $r->header('authorization');
        return preg_match('/^Bearer\s+(\S+)$/i', $header, $m) === 1 && hash_equals($this->token, $m[1]);
    }

    private function unauthorized(): HttpReply
    {
        $reply = HttpReply::error(401, 'Missing or invalid bearer token.');
        $reply->headers['www-authenticate'] = 'Bearer';
        return $reply;
    }

    /** @return array<string, mixed> */
    private function body(HttpRequest $r): array
    {
        if (trim($r->body) === '') {
            return [];
        }
        $data = json_decode($r->body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new \InvalidArgumentException('Request body must be a JSON object.');
        }
        return $data;
    }

    /** @param array<string, mixed> $body */
    private static function str(array $body, string $key, bool $required = true): ?string
    {
        $v = $body[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw new \InvalidArgumentException("{$key} is required.");
            }
            return null;
        }
        if (!is_string($v)) {
            throw new \InvalidArgumentException("{$key} must be a string.");
        }
        return $v;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed> merged browser_config + crawler_config + options
     */
    private static function options(array $body): array
    {
        foreach (['browser_config', 'crawler_config', 'options'] as $k) {
            if (isset($body[$k]) && !is_array($body[$k])) {
                throw new \InvalidArgumentException("{$k} must be an object.");
            }
        }
        return Config::merge(
            Value::assoc((array) ($body['browser_config'] ?? [])),
            Value::assoc((array) ($body['crawler_config'] ?? [])),
            Value::assoc((array) ($body['options'] ?? [])),
        );
    }

    private function base(HttpRequest $r): string
    {
        $proto = $r->header('x-forwarded-proto') === 'https' ? 'https' : 'http';
        $host = (string) ($r->header('host') ?? 'localhost');
        return $proto . '://' . (preg_match('/^[A-Za-z0-9.:\[\]-]+$/', $host) === 1 ? $host : 'localhost');
    }

    // ---- handlers ----------------------------------------------------------

    private function index(HttpRequest $r): HttpReply
    {
        return HttpReply::json([
            'name' => 'pam-crawl',
            'version' => Service::VERSION,
            'features' => Integrations::features(),
            'endpoints' => array_map(static fn (array $route): string => $route[0] . ' ' . trim(str_replace(['#^', '$#', '/?', '(?<id>[A-Za-z0-9_]+)', '(?<url>.+)'], ['', '', '', '{id}', '{url}'], $route[1])), self::ROUTES),
        ]);
    }

    private function health(): HttpReply
    {
        return HttpReply::json(['status' => 'ok', 'timestamp' => microtime(true), 'version' => Service::VERSION]);
    }

    private function metrics(HttpRequest $r): HttpReply
    {
        if (($r->query['format'] ?? null) === 'json' || str_starts_with((string) $r->header('accept'), 'application/json')) {
            return HttpReply::json($this->stats());
        }
        return HttpReply::text($this->metrics->render(), 'text/plain; version=0.0.4; charset=utf-8');
    }

    /** @return array<string, mixed> */
    private function stats(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        return ['version' => Service::VERSION, 'timestamp' => microtime(true)] + $this->metrics->summary() + ['worker' => [
            'pid' => getmypid(),
            'memory' => memory_get_usage(),
            'peak_memory' => memory_get_peak_usage(),
            'load' => $load === false ? [] : array_map(static fn (float $l): float => round($l, 2), $load),
            'uptime_s' => round(microtime(true) - $this->started, 1),
            'renderer' => $this->service->canRender(),
        ]];
    }

    private function schema(): HttpReply
    {
        $l = $this->service->limits;
        return HttpReply::json([
            'crawler' => Config::schema(),
            'markdown_filters' => ['fit', 'raw', 'bm25', 'pruning', 'llm'],
            'limits' => ['max_urls' => $l->maxUrls, 'max_pages' => $l->maxPages, 'max_depth' => $l->maxDepth,
                'max_concurrency' => $l->maxConcurrency, 'deadline_s' => $l->deadline, 'max_body_bytes' => $l->maxBodyBytes],
            'features' => Integrations::features(),
        ]);
    }

    private function crawl(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $urls = $this->service->validateUrls($body['urls'] ?? null);
        $options = self::options($body);
        $start = microtime(true);
        $memory = memory_get_usage();
        $results = iterator_to_array($this->service->crawl($urls, $options, Value::bool($body['include_html'] ?? false)), false);
        $out = [
            'success' => true,
            'results' => $results,
            'server_processing_time_s' => round(microtime(true) - $start, 4),
            'server_memory_delta_mb' => round((memory_get_usage() - $memory) / 1048576, 3),
            'server_peak_memory_mb' => round(memory_get_peak_usage() / 1048576, 3),
        ];
        if ($this->service->ignored !== []) {
            $out['ignored_options'] = $this->service->ignored;
        }
        if ($this->service->truncated) {
            $out['truncated'] = true;
        }
        return HttpReply::json($out);
    }

    private function stream(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $urls = $this->service->validateUrls($body['urls'] ?? null);
        $options = self::options($body);
        $html = Value::bool($body['include_html'] ?? false);
        $service = $this->service;
        $metrics = $this->metrics;
        $service->crawler($urls, $options); // validate options before the 200 is committed
        $lines = (static function () use ($service, $metrics, $urls, $options, $html): \Generator {
            try {
                foreach ($service->crawl($urls, $options, $html) as $row) {
                    yield Result::json($row) . "\n";
                }
                yield Result::json(['status' => 'completed'] + ($service->truncated ? ['truncated' => true] : [])) . "\n";
            } catch (\Throwable $e) {
                yield Result::json(['status' => 'error', 'error' => $e->getMessage()]) . "\n";
            } finally {
                $metrics->flush();
            }
        })();
        return HttpReply::ndjson($lines);
    }

    private function md(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $url = (string) self::str($body, 'url');
        $f = strtolower((string) (self::str($body, 'f', false) ?? 'fit'));
        $q = self::str($body, 'q', false);
        $c = Value::text($body['c'] ?? '0');
        $markdown = $this->service->markdown($url, $f, $q, $c, self::options($body));
        return HttpReply::json(['url' => $url, 'filter' => $f, 'query' => $q, 'cache' => $c, 'markdown' => $markdown, 'success' => true]);
    }

    private function html(HttpRequest $r): HttpReply
    {
        $url = (string) self::str($this->body($r), 'url');
        return HttpReply::json(['html' => $this->service->html($url), 'url' => $url, 'success' => true]);
    }

    private function extract(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $url = (string) self::str($body, 'url');
        $schema = $body['schema'] ?? null;
        if ($schema !== null && !is_array($schema)) {
            throw new \InvalidArgumentException('schema must be an object.');
        }
        $data = $this->service->extract($url, $schema === null ? null : Value::assoc($schema), self::str($body, 'dto', false), self::str($body, 'each', false), self::options($body));
        return HttpReply::json(['success' => true, 'url' => $url, 'data' => $data]);
    }

    private function seed(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $domain = self::str($body, 'domain', false) ?? (string) self::str($body, 'url');
        $config = is_array($body['config'] ?? null) ? $body['config'] : $body; // crawl4ai SeedingConfig
        unset($config['domain'], $config['url']);
        $urls = $this->service->seed($domain, $config);
        return HttpReply::json(['success' => true, 'domain' => $domain, 'count' => count($urls), 'urls' => $urls]);
    }

    private function crawlJob(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $urls = $this->service->validateUrls($body['urls'] ?? null);
        $options = self::options($body);
        $this->service->crawler($urls, $options); // fail fast on bad options
        $job = $this->jobs->submit('crawl', $urls, [
            'urls' => $urls,
            'options' => $options,
            'include_html' => Value::bool($body['include_html'] ?? false),
            'webhook' => Jobs::webhook($body['webhook_config'] ?? null, $this->service->guard),
        ]);
        return HttpReply::json(Jobs::view($job, $this->base($r)), 202);
    }

    private function llmJob(HttpRequest $r): HttpReply
    {
        if (!Integrations::llm()) {
            throw new Unavailable('LLM support (Pam\\Crawl\\Llm) is not installed in this build.');
        }
        $body = $this->body($r);
        $url = $this->service->guard->check((string) self::str($body, 'url'));
        $schema = $body['schema'] ?? null;
        if (is_string($schema)) {
            $schema = json_decode($schema, true, 64, JSON_THROW_ON_ERROR);
        }
        $job = $this->jobs->submit('llm', [$url], [
            'url' => $url,
            'q' => (string) self::str($body, 'q'),
            'schema' => is_array($schema) ? $schema : null,
            'webhook' => Jobs::webhook($body['webhook_config'] ?? null, $this->service->guard),
        ]);
        return HttpReply::json(Jobs::view($job, $this->base($r)), 202);
    }

    /** @param array<string, string> $params */
    private function job(HttpRequest $r, array $params): HttpReply
    {
        $job = $this->jobs->store->get($params['id']);
        if ($job === null || ($job['type'] === 'llm') !== str_starts_with($r->path, '/llm/')) {
            return HttpReply::error(404, 'Task not found.');
        }
        return HttpReply::json(Jobs::view($job, $this->base($r)));
    }

    /** @param array<string, string> $params */
    private function llm(HttpRequest $r, array $params): HttpReply
    {
        $url = rawurldecode($params['url']);
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }
        $q = $r->query['q'] ?? null;
        if (!is_string($q) || trim($q) === '') {
            throw new \InvalidArgumentException('Query parameter q is required.');
        }
        return HttpReply::json(['answer' => $this->service->ask($url, $q)]);
    }

    private function ask(HttpRequest $r): HttpReply
    {
        $q = $r->query;
        $query = is_string($q['query'] ?? null) ? $q['query'] : (is_string($q['q'] ?? null) ? $q['q'] : null);
        $type = is_string($q['context_type'] ?? null) ? $q['context_type'] : 'all';
        $ratio = is_numeric($q['score_ratio'] ?? null) ? (float) $q['score_ratio'] : 0.5;
        $max = is_numeric($q['max_results'] ?? null) ? (int) $q['max_results'] : 20;
        if ($ratio < 0 || $ratio > 1 || $max < 1) {
            throw new \InvalidArgumentException('score_ratio must be 0..1 and max_results >= 1.');
        }
        return HttpReply::json($this->docs->ask($query, $type, $ratio, min($max, 200)));
    }

    private function screenshot(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $wait = $body['screenshot_wait_for'] ?? 2;
        $shot = $this->service->screenshot((string) self::str($body, 'url'), is_int($wait) || is_float($wait) ? (float) $wait : 2.0, Value::bool($body['wait_for_images'] ?? false));
        return HttpReply::json(['success' => true] + $shot);
    }

    private function pdf(HttpRequest $r): HttpReply
    {
        return HttpReply::json(['success' => true] + $this->service->pdf((string) self::str($this->body($r), 'url')));
    }

    private function executeJs(HttpRequest $r): HttpReply
    {
        $body = $this->body($r);
        $scripts = $body['scripts'] ?? null;
        $list = [];
        foreach (is_array($scripts) && array_is_list($scripts) ? $scripts : [null] as $script) {
            if (!is_string($script) || trim($script) === '') {
                throw new \InvalidArgumentException('scripts must be a list of JavaScript snippets.');
            }
            $list[] = $script;
        }
        return HttpReply::json($this->service->executeJs((string) self::str($body, 'url'), $list));
    }

    private function playground(): HttpReply
    {
        return self::page('playground.html');
    }

    private function dashboard(): HttpReply
    {
        return self::page('dashboard.html');
    }

    private function monitor(): HttpReply
    {
        return new HttpReply(307, ['location' => '/dashboard'], '');
    }

    private function monitorHealth(): HttpReply
    {
        return HttpReply::json(['status' => 'ok'] + $this->stats());
    }

    private static function page(string $file): HttpReply
    {
        $html = (string) file_get_contents(__DIR__ . '/ui/' . $file);
        $reply = HttpReply::text($html, 'text/html; charset=utf-8');
        $reply->headers += ['content-security-policy' => self::UI_CSP, 'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer', 'cache-control' => 'no-cache'];
        return $reply;
    }

    private function mcp(HttpRequest $r): HttpReply
    {
        if ($this->mcp === null) {
            return HttpReply::error(404, 'MCP is disabled.');
        }
        $response = $this->mcp->handleRaw($r->body);
        if ($response === null) {
            return new HttpReply(202, [], '');
        }
        $reply = HttpReply::text($response, 'application/json');
        if (str_contains($response, '"protocolVersion"')) {
            $reply->headers['mcp-session-id'] = bin2hex(random_bytes(16));
        }
        return $reply;
    }

    /**
     * Legacy MCP HTTP+SSE transport (crawl4ai /mcp/sse): the stream first sends an
     * `endpoint` event, then every JSON-RPC response as a `message` event. Responses
     * are queued on disk, so the POST may be handled by any worker.
     */
    private function mcpSse(): HttpReply
    {
        if ($this->mcp === null || $this->sessions === null) {
            return HttpReply::error(404, 'MCP SSE transport is disabled.');
        }
        $sessions = $this->sessions;
        $id = $sessions->open();
        $events = (static function () use ($sessions, $id): \Generator {
            try {
                yield 'event: endpoint' . "\n" . 'data: /mcp/messages/?session_id=' . $id . "\n\n";
                $deadline = microtime(true) + $sessions->ttl;
                $ping = microtime(true);
                $wait = 0.05;
                while (microtime(true) < $deadline && $sessions->exists($id)) {
                    $sessions->heartbeat($id);
                    $messages = $sessions->pull($id);
                    foreach ($messages as $message) {
                        yield 'event: message' . "\n" . 'data: ' . str_replace(["\r", "\n"], '', $message) . "\n\n";
                    }
                    if (microtime(true) - $ping >= 15) {
                        $ping = microtime(true);
                        yield ': ping' . "\n\n"; // keeps proxies from closing an idle stream
                    }
                    // poll fast while busy, back off to 250 ms when idle
                    $wait = $messages !== [] ? 0.05 : min(0.25, $wait * 1.5);
                    self::sleep($wait);
                }
            } finally {
                $sessions->close($id);
            }
        })();
        return new HttpReply(200, ['content-type' => 'text/event-stream', 'cache-control' => 'no-cache', 'x-accel-buffering' => 'no', 'mcp-session-id' => $id], $events);
    }

    /** POST /mcp/messages/?session_id=: handled here, answered on the session's SSE stream. */
    private function mcpMessage(HttpRequest $r): HttpReply
    {
        if ($this->mcp === null || $this->sessions === null) {
            return HttpReply::error(404, 'MCP SSE transport is disabled.');
        }
        $id = Value::text($r->query['session_id'] ?? $r->header('mcp-session-id') ?? '');
        if (!$this->sessions->alive($id)) {
            return HttpReply::error(404, 'Could not find session.');
        }
        $response = $this->mcp->handleRaw($r->body);
        if ($response !== null) {
            $this->sessions->push($id, $response);
        }
        return HttpReply::text('Accepted', status: 202);
    }

    private function mcpWs(): HttpReply
    {
        return HttpReply::error(501, 'MCP over WebSocket is not available: the PAM runtime upgrades WebSockets only on /ws with its own event envelope ({"event","data"}), not raw JSON-RPC frames. Use POST /mcp (streamable HTTP) or GET /mcp/sse.');
    }

    /** Waits without blocking other requests on the PAM runtime (Fiber suspension), else usleep. */
    private static function sleep(float $seconds): void
    {
        if (function_exists('Pam\\Async\\delay') && \Fiber::getCurrent() !== null) {
            \call_user_func('Pam\\Async\\delay', $seconds);
            return;
        }
        usleep((int) ($seconds * 1_000_000));
    }
}
