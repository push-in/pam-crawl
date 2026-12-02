<?php

declare(strict_types=1);

namespace Pam\Crawl\Mcp;

use Pam\Crawl\Api\CrawlFailed;
use Pam\Crawl\Api\Result;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\Unavailable;

/**
 * Model Context Protocol server (JSON-RPC 2.0). Transport-agnostic: stdio
 * (`crawl mcp`) feeds it one line per message, the HTTP server feeds it the
 * POST /mcp body (streamable HTTP, JSON responses).
 */
final class Server
{
    public const array PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const int PARSE_ERROR = -32700;
    private const int INVALID_REQUEST = -32600;
    private const int METHOD_NOT_FOUND = -32601;
    private const int INVALID_PARAMS = -32602;
    private const int INTERNAL_ERROR = -32603;

    private readonly Tools $tools;

    public function __construct(Service $service)
    {
        $this->tools = new Tools($service);
    }

    /** Handles one raw message (object or batch); null when nothing must be sent back. */
    public function handleRaw(string $raw): ?string
    {
        try {
            $message = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return Result::json(self::error(null, self::PARSE_ERROR, 'Parse error: ' . $e->getMessage()));
        }
        if (is_array($message) && array_is_list($message) && $message !== []) {
            $responses = array_values(array_filter(array_map($this->handle(...), $message)));
            return $responses === [] ? null : Result::json($responses);
        }
        $response = $this->handle($message);
        return $response === null ? null : Result::json($response);
    }

    /** @return array<string, mixed>|null */
    public function handle(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
            if (is_array($message) && !isset($message['method']) && (isset($message['result']) || isset($message['error']))) {
                return null; // a response to a server->client request; we never send any
            }
            return self::error(is_array($message) ? self::id($message) : null, self::INVALID_REQUEST, 'Invalid Request');
        }
        $isNotification = !array_key_exists('id', $message);
        $id = self::id($message);
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return $isNotification ? null : self::error($id, self::INVALID_PARAMS, 'params must be an object');
        }
        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->list()],
                'tools/call' => $this->call($params),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => new \stdClass(),
                default => str_starts_with($message['method'], 'notifications/')
                    ? null
                    : throw new MethodNotFound("Method not found: {$message['method']}"),
            };
        } catch (MethodNotFound $e) {
            return $isNotification ? null : self::error($id, self::METHOD_NOT_FOUND, $e->getMessage());
        } catch (InvalidParams $e) {
            return $isNotification ? null : self::error($id, self::INVALID_PARAMS, $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[pam-crawl mcp] ' . $e::class . ': ' . $e->getMessage());
            return $isNotification ? null : self::error($id, self::INTERNAL_ERROR, 'Internal error');
        }
        if ($isNotification || $result === null) {
            return null;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'pam-crawl', 'title' => 'PAM Crawl', 'version' => Service::VERSION],
            'instructions' => 'Browserless web crawler. Use md for clean Markdown of one page, crawl for several pages or a site, links to explore, seed to discover URLs; screenshot, pdf and execute_js need the browser plugin (pushinbr/pam-crawl-browser).',
        ];
    }

    /**
     * Tool failures are reported in-band (isError) so the model can react; protocol misuse is a JSON-RPC error.
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function call(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name)) {
            throw new InvalidParams('tools/call requires a tool name');
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            throw new InvalidParams('arguments must be an object');
        }
        try {
            return $this->tools->call($name, $args);
        } catch (InvalidParams $e) {
            throw $e;
        } catch (\InvalidArgumentException | CrawlFailed | Unavailable | \Pam\Crawl\Llm\LlmException $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }
    }

    /** @param array<mixed> $message */
    private static function id(array $message): string|int|null
    {
        $id = $message['id'] ?? null;
        return is_string($id) || is_int($id) ? $id : null;
    }

    /** @return array<string, mixed> */
    private static function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * Serves newline-delimited JSON-RPC on stdin/stdout until EOF. Logs go to stderr only.
     * @param resource $in
     * @param resource $out
     */
    public function serveStdio($in = STDIN, $out = STDOUT): void
    {
        while (($line = fgets($in, 4 * 1024 * 1024)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $response = $this->handleRaw($line);
            if ($response !== null) {
                fwrite($out, $response . "\n");
                fflush($out);
            }
            gc_collect_cycles();
        }
    }
}
