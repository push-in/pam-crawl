<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Server;

use Pam\Crawl\Api\Limits;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Mcp\Server as McpServer;
use Pam\Crawl\Server\App;
use Pam\Crawl\Server\Bootstrap;
use Pam\Crawl\Server\BrowserGuard;
use Pam\Crawl\Server\HttpRequest;
use Pam\Crawl\Server\JobStore;
use Pam\Crawl\Server\Jobs;
use Pam\Crawl\Server\Metrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Board #882: pages in the user's browser must not drive the server (CSRF, DNS rebinding). */
final class BrowserGuardTest extends TestCase
{
    private const string RAW = 'raw:<html><head><title>Doc</title></head><body><article><p>Paragraph long enough to be kept by the content filter.</p></article></body></html>';

    private string $dir;

    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pam-crawl-guard-' . bin2hex(random_bytes(4));
        foreach (['CRAWL_API_TOKEN', 'CRAWL_ALLOW_NO_TOKEN'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir . '/jobs');
        @rmdir($this->dir);
    }

    private function app(BrowserGuard $guard = new BrowserGuard(), ?string $token = null): App
    {
        @mkdir($this->dir, 0700, true);
        $service = new Service(new UrlGuard(), new Limits(maxUrls: 3, maxBodyBytes: 4096));
        $metrics = new Metrics($this->dir . '/metrics.json');
        $jobs = new Jobs(new JobStore($this->dir . '/jobs'), $service, $metrics, static function (): void {
        });
        return new App($service, $jobs, $metrics, $token, new McpServer($service), browser: $guard);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function post(string $path, string $body, array $headers): HttpRequest
    {
        return new HttpRequest('POST', $path, [], array_change_key_case($headers), $body);
    }

    public function testTheCardReproductionIsRefused(): void
    {
        $app = $this->app();
        $rebound = $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'rebind.attacker.example:18911']));
        self::assertSame(403, $rebound->status);
        self::assertStringContainsString('CRAWL_ALLOWED_HOSTS', (string) $rebound->body);

        $job = $app->handle(self::post('/crawl/job', '{"urls":["https://example.com/"]}', [
            'Host' => '127.0.0.1:18911', 'Origin' => 'https://attacker.example', 'Content-Type' => 'text/plain',
        ]));
        self::assertSame(403, $job->status);

        $mcp = $app->handle(self::post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [
            'Host' => '127.0.0.1:18911', 'Origin' => 'https://attacker.example', 'Content-Type' => 'text/plain',
        ]));
        self::assertSame(403, $mcp->status);
        self::assertStringNotContainsString('tools', (string) $mcp->body);
    }

    public function testClientsWithoutABrowserKeepWorking(): void
    {
        $app = $this->app();
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => '127.0.0.1:18911']))->status);
        $md = $app->handle(HttpRequest::json('POST', '/md', ['url' => self::RAW], ['host' => 'localhost:11235']));
        self::assertSame(200, $md->status, (string) $md->body);
        $mcp = $app->handle(HttpRequest::json('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['host' => '[::1]:11235']));
        self::assertSame(200, $mcp->status);
        self::assertStringContainsString('crawl', (string) $mcp->body);
        // HTTP/1.0 without Host: no browser sends that
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/health'))->status);
    }

    public function testABodyThatIsNotJsonIsRefusedEvenWithoutOrigin(): void
    {
        $app = $this->app();
        foreach (['text/plain', 'application/x-www-form-urlencoded', 'multipart/form-data; boundary=x', ''] as $type) {
            $headers = ['host' => '127.0.0.1:11235'] + ($type === '' ? [] : ['content-type' => $type]);
            $reply = $app->handle(self::post('/crawl/job', '{"urls":["https://example.com/"]}', $headers));
            self::assertSame(415, $reply->status, "Content-Type '{$type}'");
        }
        foreach (['application/json; charset=utf-8', 'Application/JSON', 'application/vnd.api+json'] as $type) {
            $reply = $app->handle(self::post('/md', (string) json_encode(['url' => self::RAW]), ['content-type' => $type]));
            self::assertSame(200, $reply->status, "Content-Type '{$type}'");
        }
        // no body, no type needed
        self::assertNotSame(415, $app->handle(self::post('/mcp/messages', '', []))->status);
    }

    public function testAFormTheRuntimeAlreadyParsedIsStillRefused(): void
    {
        // the runtime consumes form and multipart bodies and hands over body === ''
        $app = $this->app();
        foreach (['multipart/form-data; boundary=x', 'application/x-www-form-urlencoded', 'text/plain'] as $type) {
            $reply = $app->handle(self::post('/md', '', ['host' => '127.0.0.1:11235', 'content-type' => $type]));
            self::assertSame(415, $reply->status, "Content-Type '{$type}' with the body parsed away");
        }
    }

    public function testATokenHolderReachesAnExposedServerByAnyName(): void
    {
        // QA of #882: `crawl serve --host 0.0.0.0 --token t`, called by the machine's LAN address
        $app = $this->app(token: 't');
        $body = (string) json_encode(['url' => self::RAW]);
        $lan = ['host' => '192.168.1.176:18882', 'content-type' => 'application/json'];

        self::assertSame(200, $app->handle(self::post('/md', $body, $lan + ['authorization' => 'Bearer t']))->status);
        self::assertSame(200, $app->handle(self::post('/md', $body, $lan + ['authorization' => 'bearer t', 'origin' => 'https://other.example', 'sec-fetch-site' => 'cross-site']))->status, 'a page cannot send the token: the browser checks do not apply');
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'crawl.lan', 'authorization' => 'Bearer t']))->status);

        // without the token, or with a wrong one, the browser checks run first
        self::assertSame(403, $app->handle(self::post('/md', $body, $lan))->status);
        self::assertSame(403, $app->handle(self::post('/md', $body, $lan + ['authorization' => 'Bearer wrong']))->status);
        self::assertSame(403, $app->handle(new HttpRequest('GET', '/health', [], ['host' => 'rebind.attacker.example']))->status, 'public routes have no token to show');
        // on loopback, the token is still required
        self::assertSame(401, $app->handle(self::post('/md', $body, ['host' => '127.0.0.1:18882', 'content-type' => 'application/json']))->status);
        // the token does not lift the body check
        self::assertSame(415, $app->handle(self::post('/md', $body, ['content-type' => 'text/plain', 'authorization' => 'Bearer t'] + $lan))->status);
    }

    public function testAnAuthorizationHeaderMeansNothingWithoutAConfiguredToken(): void
    {
        $app = $this->app();
        $reply = $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'rebind.attacker.example', 'authorization' => 'Bearer anything']));
        self::assertSame(403, $reply->status);
        $reply = $app->handle(self::post('/crawl/job', '{"urls":["https://example.com/"]}', [
            'host' => '127.0.0.1:11235', 'origin' => 'https://attacker.example', 'content-type' => 'application/json', 'authorization' => 'Bearer ',
        ]));
        self::assertSame(403, $reply->status);
    }

    public function testTheServersOwnPagesMayCallIt(): void
    {
        $app = $this->app();
        foreach ([['127.0.0.1:11235', 'http://127.0.0.1:11235'], ['localhost:8080', 'http://LOCALHOST:8080/'], ['[::1]:11235', 'http://[::1]:11235']] as [$host, $origin]) {
            $reply = $app->handle(HttpRequest::json('POST', '/md', ['url' => self::RAW], ['host' => $host, 'origin' => $origin, 'sec-fetch-site' => 'same-origin']));
            self::assertSame(200, $reply->status, "{$origin} on {$host}");
        }
        // another port is another origin
        $other = $app->handle(HttpRequest::json('POST', '/md', ['url' => self::RAW], ['host' => '127.0.0.1:11235', 'origin' => 'http://127.0.0.1:3000']));
        self::assertSame(403, $other->status);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedOrigins(): iterable
    {
        yield 'other site' => ['https://attacker.example'];
        yield 'null (sandboxed frame, file:)' => ['null'];
        yield 'not an http origin' => ['chrome-extension://abc'];
        yield 'loopback lookalike' => ['http://127.0.0.1.attacker.example:11235'];
    }

    #[DataProvider('refusedOrigins')]
    public function testForeignOriginsAreRefusedOnEveryRoute(string $origin): void
    {
        $app = $this->app();
        foreach ([new HttpRequest('GET', '/metrics'), new HttpRequest('GET', '/mcp/ws'), new HttpRequest('GET', '/crawl/job/crawl_x'), HttpRequest::json('POST', '/md', ['url' => self::RAW])] as $request) {
            $request = new HttpRequest($request->method, $request->path, [], ['host' => '127.0.0.1:11235', 'origin' => $origin] + $request->headers, $request->body);
            self::assertSame(403, $app->handle($request)->status, "{$request->method} {$request->path}");
        }
    }

    public function testRequestsAPageTriggersWithoutOriginAreRefused(): void
    {
        $app = $this->app();
        // <img src="http://127.0.0.1:11235/llm/https://example.com/?q=…">: GET, no Origin
        foreach (['cross-site', 'same-site', 'CROSS-SITE'] as $site) {
            $reply = $app->handle(new HttpRequest('GET', '/llm/https://example.com/', ['q' => 'x'], ['host' => '127.0.0.1:11235', 'sec-fetch-site' => $site]));
            self::assertSame(403, $reply->status, $site);
            self::assertSame(403, $app->handle(new HttpRequest('GET', '/metrics', [], ['sec-fetch-site' => $site]))->status, $site);
        }
        // a link or bookmark to the static pages still opens them; they carry no data
        foreach (['/playground', '/dashboard', '/health'] as $path) {
            self::assertSame(200, $app->handle(new HttpRequest('GET', $path, [], ['host' => '127.0.0.1:11235', 'sec-fetch-site' => 'cross-site']))->status, $path);
        }
        // typed in the address bar / same origin
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['sec-fetch-site' => 'none']))->status);
    }

    public function testAllowedHostsAndOriginsAreConfigurable(): void
    {
        $app = $this->app(new BrowserGuard(['Crawl.Example.com', 'crawl'], ['https://App.example.com/']));
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'crawl.example.com.']))->status);
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'crawl:11235']))->status);
        self::assertSame(403, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'evil.crawl.example.com']))->status);
        // behind a TLS proxy the page origin is https while Host stays the public name
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'crawl.example.com', 'origin' => 'https://crawl.example.com']))->status);

        $cors = $app->handle(HttpRequest::json('POST', '/md', ['url' => self::RAW], ['host' => 'crawl.example.com', 'origin' => 'https://app.example.com', 'sec-fetch-site' => 'same-site']));
        self::assertSame(200, $cors->status);
        self::assertSame(403, $app->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'crawl.example.com', 'origin' => 'https://app.example.com.evil']))->status);

        $any = $this->app(new BrowserGuard(['*']));
        self::assertSame(200, $any->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'whatever.example:1']))->status);
        self::assertSame(403, $any->handle(new HttpRequest('GET', '/metrics', [], ['host' => 'bad host']))->status);
    }

    public function testFromEnvReadsCommaSeparatedLists(): void
    {
        $saved = [getenv('CRAWL_ALLOWED_HOSTS'), getenv('CRAWL_ALLOWED_ORIGINS')];
        try {
            putenv('CRAWL_ALLOWED_HOSTS= crawl.internal , ,other');
            putenv('CRAWL_ALLOWED_ORIGINS=https://app.example.com');
            $guard = BrowserGuard::fromEnv();
            self::assertTrue($guard->hostAllowed('crawl.internal:11235'));
            self::assertTrue($guard->hostAllowed('other'));
            self::assertFalse($guard->hostAllowed('crawl.internal.attacker'));
            self::assertNull($guard->checkSource(new HttpRequest('GET', '/', [], ['host' => 'other', 'origin' => 'https://app.example.com'])));
        } finally {
            putenv($saved[0] === false ? 'CRAWL_ALLOWED_HOSTS' : 'CRAWL_ALLOWED_HOSTS=' . $saved[0]);
            putenv($saved[1] === false ? 'CRAWL_ALLOWED_ORIGINS' : 'CRAWL_ALLOWED_ORIGINS=' . $saved[1]);
        }
    }

    public function testAPublicBindNeedsAToken(): void
    {
        foreach (['127.0.0.1', '127.0.0.53', 'localhost', '::1', '[::1]'] as $loopback) {
            Bootstrap::assertTokenForBind($loopback);
        }
        foreach (['0.0.0.0', '::', '192.168.1.10', 'crawl.example.com', '127.0.0.1.nip.io'] as $public) {
            try {
                Bootstrap::assertTokenForBind($public);
                self::fail("{$public} without a token must be refused");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('CRAWL_API_TOKEN', $e->getMessage());
            }
        }
        putenv('CRAWL_API_TOKEN=secret');
        Bootstrap::assertTokenForBind('0.0.0.0');
        putenv('CRAWL_API_TOKEN');
        putenv('CRAWL_ALLOW_NO_TOKEN=1');
        Bootstrap::assertTokenForBind('0.0.0.0');
        $this->addToAssertionCount(1);
    }
}
