<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Mcp;

use Pam\Crawl\Api\Service;
use Pam\Crawl\Mcp\Server;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    private const string RAW = 'raw:<html><body><main><h1>Docs</h1><p>Install the crawler with composer and run it from the command line.</p><a href="/guide">Guide</a><a href="https://other.example/x">Other</a></main></body></html>';

    private Server $mcp;

    protected function setUp(): void
    {
        $this->mcp = new Server(new Service());
    }

    /** @param array<string, mixed> $params */
    private function rpc(string $method, array $params = [], int|string|null $id = 1): ?array
    {
        $msg = ['jsonrpc' => '2.0', 'method' => $method] + ($params === [] ? [] : ['params' => $params]);
        if ($id !== null) {
            $msg['id'] = $id;
        }
        $raw = $this->mcp->handleRaw(json_encode($msg, JSON_THROW_ON_ERROR));
        return $raw === null ? null : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    }

    public function testInitializeNegotiatesVersion(): void
    {
        $r = $this->rpc('initialize', ['protocolVersion' => '2024-11-05', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
        self::assertSame('2.0', $r['jsonrpc']);
        self::assertSame(1, $r['id']);
        self::assertSame('2024-11-05', $r['result']['protocolVersion']);
        self::assertSame('pam-crawl', $r['result']['serverInfo']['name']);
        self::assertArrayHasKey('tools', $r['result']['capabilities']);
        self::assertSame(Server::PROTOCOL_VERSIONS[0], $this->rpc('initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);
    }

    public function testNotificationsGetNoResponse(): void
    {
        self::assertNull($this->rpc('notifications/initialized', id: null));
        self::assertNull($this->rpc('unknown/notification', id: null));
    }

    public function testPingReturnsEmptyObject(): void
    {
        $raw = $this->mcp->handleRaw('{"jsonrpc":"2.0","id":"a","method":"ping"}');
        self::assertSame('{"jsonrpc":"2.0","id":"a","result":{}}', $raw);
    }

    public function testToolsListHasSchemas(): void
    {
        $tools = array_column($this->rpc('tools/list')['result']['tools'], null, 'name');
        foreach (['md', 'html', 'crawl', 'links', 'seed'] as $name) {
            self::assertArrayHasKey($name, $tools);
            self::assertSame('object', $tools[$name]['inputSchema']['type']);
            self::assertNotEmpty($tools[$name]['inputSchema']['required']);
            self::assertNotSame('', $tools[$name]['description']);
        }
        self::assertSame(['url'], $tools['md']['inputSchema']['required']);
    }

    public function testCallMdAndLinksOffline(): void
    {
        $md = $this->rpc('tools/call', ['name' => 'md', 'arguments' => ['url' => self::RAW, 'f' => 'raw']])['result'];
        self::assertArrayNotHasKey('isError', $md);
        self::assertSame('text', $md['content'][0]['type']);
        self::assertStringContainsString('# Docs', $md['content'][0]['text']);

        $links = $this->rpc('tools/call', ['name' => 'links', 'arguments' => ['url' => self::RAW]])['result'];
        self::assertArrayHasKey('structuredContent', $links);
        self::assertArrayHasKey('internal', $links['structuredContent']);
        self::assertArrayHasKey('external', $links['structuredContent']);
    }

    public function testCrawlToolReturnsMarkdownPerPage(): void
    {
        $r = $this->rpc('tools/call', ['name' => 'crawl', 'arguments' => ['urls' => [self::RAW], 'output' => 'markdown']])['result'];
        self::assertStringContainsString('Install the crawler', $r['content'][0]['text']);
        $json = $this->rpc('tools/call', ['name' => 'crawl', 'arguments' => ['urls' => [self::RAW], 'output' => 'json']])['result'];
        self::assertTrue($json['structuredContent']['results'][0]['success']);
    }

    public function testToolFailuresAreInBand(): void
    {
        $r = $this->rpc('tools/call', ['name' => 'md', 'arguments' => ['url' => 'http://127.0.0.1/']])['result'];
        self::assertTrue($r['isError']);
        self::assertStringContainsString('private', $r['content'][0]['text']);
        $r = $this->rpc('tools/call', ['name' => 'md', 'arguments' => ['url' => self::RAW, 'f' => 'nope']])['result'];
        self::assertTrue($r['isError']);
    }

    public function testProtocolErrors(): void
    {
        self::assertSame(-32602, $this->rpc('tools/call', ['name' => 'nope'])['error']['code']);
        self::assertSame(-32602, $this->rpc('tools/call', ['name' => 'md', 'arguments' => []])['error']['code']);
        self::assertSame(-32602, $this->rpc('tools/call', ['arguments' => []])['error']['code']);
        self::assertSame(-32601, $this->rpc('does/not/exist')['error']['code']);

        $parse = json_decode((string) $this->mcp->handleRaw('{oops'), true);
        self::assertSame(-32700, $parse['error']['code']);
        self::assertNull($parse['id']);

        $invalid = json_decode((string) $this->mcp->handleRaw('{"jsonrpc":"1.0","id":9,"method":"ping"}'), true);
        self::assertSame(-32600, $invalid['error']['code']);
        self::assertSame(9, $invalid['id']);
    }

    public function testBatch(): void
    {
        $raw = $this->mcp->handleRaw('[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","method":"notifications/initialized"},{"jsonrpc":"2.0","id":2,"method":"tools/list"}]');
        $out = json_decode((string) $raw, true);
        self::assertCount(2, $out);
        self::assertSame([1, 2], array_column($out, 'id'));
    }

    public function testStdioLoop(): void
    {
        $in = fopen('php://memory', 'w+');
        fwrite($in, "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\"}\n\n{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"ping\"}\n");
        rewind($in);
        $out = fopen('php://memory', 'w+');
        $this->mcp->serveStdio($in, $out);
        rewind($out);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($out))));
        self::assertSame(['{"jsonrpc":"2.0","id":1,"result":{}}', '{"jsonrpc":"2.0","id":2,"result":{}}'], $lines);
    }
}
