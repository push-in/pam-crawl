<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Server;

use Pam\Crawl\Api\Limits;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Mcp\Server as McpServer;
use Pam\Crawl\Server\App;
use Pam\Crawl\Server\Busy;
use Pam\Crawl\Server\HttpRequest;
use Pam\Crawl\Server\JobStore;
use Pam\Crawl\Server\Jobs;
use Pam\Crawl\Server\McpSessions;
use Pam\Crawl\Server\Metrics;
use PHPUnit\Framework\TestCase;

/** Legacy MCP HTTP+SSE transport: stream + POST /mcp/messages through file-backed queues. */
final class McpSseTest extends TestCase
{
    private const array JSON = ['content-type' => 'application/json'];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pam-crawl-sse-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($this->dir);
    }

    private function app(McpSessions $sessions, ?string $token = null): App
    {
        $service = new Service(new UrlGuard(), new Limits(maxUrls: 3, maxBodyBytes: 4096));
        $metrics = new Metrics($this->dir . '/metrics.json');
        $jobs = new Jobs(new JobStore($this->dir . '/jobs'), $service, $metrics, static function (): void {
        });
        return new App($service, $jobs, $metrics, $token, new McpServer($service), sessions: $sessions);
    }

    public function testStreamAnnouncesEndpointAndDeliversResponses(): void
    {
        $sessions = new McpSessions($this->dir . '/mcp');
        $app = $this->app($sessions);
        $reply = $app->handle(new HttpRequest('GET', '/mcp/sse'));
        self::assertSame(200, $reply->status);
        self::assertSame('text/event-stream', $reply->headers['content-type']);
        self::assertIsNotString($reply->body);
        self::assertInstanceOf(\Generator::class, $reply->body);
        $stream = $reply->body;
        $first = (string) $stream->current();
        self::assertMatchesRegularExpression('#^event: endpoint\ndata: /mcp/messages/\?session_id=([0-9a-f]{32})\n\n$#', $first);
        preg_match('/session_id=([0-9a-f]{32})/', $first, $m);
        $id = $m[1];
        self::assertTrue($sessions->alive($id));

        // a second "worker" (another App on the same state dir) answers the POST
        $other = $this->app(new McpSessions($this->dir . '/mcp'));
        $post = $other->handle(new HttpRequest('POST', '/mcp/messages/', ['session_id' => $id], ['content-type' => 'application/json'],
            '{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2024-11-05"}}'));
        self::assertSame(202, $post->status);
        self::assertSame(202, $other->handle(new HttpRequest('POST', '/mcp/messages', ['session_id' => $id], self::JSON, '{"jsonrpc":"2.0","method":"notifications/initialized"}'))->status);
        self::assertSame(202, $other->handle(new HttpRequest('POST', '/mcp/messages/', ['session_id' => $id], self::JSON, '{"jsonrpc":"2.0","id":8,"method":"tools/list"}'))->status);

        $stream->next();
        $event = (string) $stream->current();
        self::assertStringStartsWith("event: message\ndata: ", $event);
        $init = json_decode(substr(trim($event), strlen("event: message\ndata: ")), true);
        self::assertIsArray($init);
        self::assertSame(7, $init['id']);
        self::assertSame('2024-11-05', $init['result']['protocolVersion']);
        $stream->next();
        $list = json_decode(substr(trim((string) $stream->current()), strlen("event: message\ndata: ")), true);
        self::assertIsArray($list);
        self::assertSame(8, $list['id']);
        self::assertContains('screenshot', array_column($list['result']['tools'], 'name'));

        // client goes away: the generator is destroyed and the session is removed
        unset($stream, $reply);
        gc_collect_cycles();
        self::assertFalse($sessions->exists($id));
        self::assertSame(404, $other->handle(new HttpRequest('POST', '/mcp/messages/', ['session_id' => $id], self::JSON, '{"jsonrpc":"2.0","id":9,"method":"ping"}'))->status);
    }

    public function testUnknownSessionWsAndAuth(): void
    {
        $app = $this->app(new McpSessions($this->dir . '/mcp'), 'secret');
        self::assertSame(401, $app->handle(new HttpRequest('GET', '/mcp/sse'))->status);
        $auth = ['authorization' => 'Bearer secret'] + self::JSON;
        self::assertSame(404, $app->handle(new HttpRequest('POST', '/mcp/messages/', ['session_id' => str_repeat('a', 32)], $auth, '{}'))->status);
        self::assertSame(404, $app->handle(new HttpRequest('POST', '/mcp/messages/', ['session_id' => '../etc'], $auth, '{}'))->status);
        $ws = $app->handle(new HttpRequest('GET', '/mcp/ws', [], $auth));
        self::assertSame(501, $ws->status);
        self::assertStringContainsString('/mcp/sse', $ws->contents());
    }

    public function testBoundsAndExpiry(): void
    {
        $sessions = new McpSessions($this->dir . '/mcp', maxSessions: 2, maxQueued: 2, idleTimeout: 1);
        $a = $sessions->open();
        $sessions->open();
        try {
            $sessions->open();
            self::fail('session cap not enforced');
        } catch (Busy) {
        }
        $sessions->push($a, '{"a":1}');
        $sessions->push($a, '{"a":2}');
        try {
            $sessions->push($a, '{"a":3}');
            self::fail('queue cap not enforced');
        } catch (Busy) {
        }
        self::assertSame(['{"a":1}', '{"a":2}'], $sessions->pull($a));
        self::assertSame([], $sessions->pull($a));
        // no heartbeat for longer than idleTimeout: pruned
        touch($sessions->dir() . '/' . $a . '/alive', time() - 10);
        self::assertFalse($sessions->alive($a));
        self::assertSame(1, $sessions->prune());
        self::assertFalse($sessions->exists($a));
        self::assertCount(1, $sessions->sessions());
    }
}
