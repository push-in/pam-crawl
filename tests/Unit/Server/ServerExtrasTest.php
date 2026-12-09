<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Server;

use Pam\Crawl\Api\Docs;
use Pam\Crawl\Api\Limits;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Render\Renderer;
use Pam\Crawl\Render\RenderOptions;
use Pam\Crawl\Server\App;
use Pam\Crawl\Server\HttpReply;
use Pam\Crawl\Server\HttpRequest;
use Pam\Crawl\Server\JobStore;
use Pam\Crawl\Server\Jobs;
use Pam\Crawl\Server\Metrics;
use PHPUnit\Framework\TestCase;

/** Playground, dashboard, /ask, metrics JSON and the browser endpoints (fake renderer, raw: pages, offline). */
final class ServerExtrasTest extends TestCase
{
    private const string RAW = 'raw:<html><head><title>Doc</title></head><body><p>Hello</p></body></html>';

    private string $dir;
    private Service $service;
    /** @var list<RenderOptions> */
    public array $rendered = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pam-crawl-extras-' . bin2hex(random_bytes(4));
        @mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir . '/jobs');
        @rmdir($this->dir);
    }

    private function app(?string $token = null, bool $renderer = false): App
    {
        $this->service = new Service(new UrlGuard(), new Limits(maxBodyBytes: 4096));
        if ($renderer) {
            $test = $this;
            $this->service->renderer = new class ($test) implements Renderer {
                public function __construct(private readonly ServerExtrasTest $test)
                {
                }

                public function render(array $requests, RenderOptions $options): iterable
                {
                    $this->test->rendered[] = $options;
                    foreach ($requests as $request) {
                        yield new Response($request, $request->url, 200, ['content-type' => ['text/html']], '<html><head><title>Rendered</title></head><body><p>JS ran</p></body></html>', 0.01,
                            artifacts: ['screenshot' => "\x89PNG\r\n", 'pdf' => '%PDF-1.7 x', 'js' => [42, 'Rendered'], 'renderer' => 'fake']);
                    }
                }

                public function close(): void
                {
                }
            };
        }
        $metrics = new Metrics($this->dir . '/metrics.json');
        $this->service->observer = $metrics->page(...);
        $jobs = new Jobs(new JobStore($this->dir . '/jobs'), $this->service, $metrics, static function (): void {
        });
        return new App($this->service, $jobs, $metrics, $token);
    }

    private function expectRefused(\Closure $guard, string $url): void
    {
        try {
            $guard($url);
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
            return;
        }
        self::fail('the guard let ' . $url . ' through');
    }

    /** @return array<mixed> */
    private static function data(HttpReply $reply): array
    {
        $data = $reply->data();
        return is_array($data) ? $data : self::fail('not JSON: ' . $reply->contents());
    }

    public function testPagesArePublicSelfContainedHtml(): void
    {
        $app = $this->app('secret');
        foreach (['/playground', '/dashboard', '/playground/'] as $path) {
            $reply = $app->handle(new HttpRequest('GET', $path));
            self::assertSame(200, $reply->status, $path);
            self::assertStringStartsWith('text/html', $reply->headers['content-type']);
            self::assertStringContainsString("connect-src 'self'", $reply->headers['content-security-policy']);
            $html = $reply->contents();
            self::assertStringContainsString('prefers-color-scheme:dark', $html);
            self::assertDoesNotMatchRegularExpression('#<(script|link)[^>]+(src|href)="(https?:)?//#', $html, 'no external assets');
            self::assertLessThan(20_000, strlen($html));
        }
        self::assertStringContainsString('visibilitychange', $app->handle(new HttpRequest('GET', '/dashboard'))->contents());
        $redirect = $app->handle(new HttpRequest('GET', '/monitor'));
        self::assertSame(307, $redirect->status);
        self::assertSame('/dashboard', $redirect->headers['location']);
        // data routes stay protected
        self::assertSame(401, $app->handle(new HttpRequest('GET', '/metrics', ['format' => 'json']))->status);
        self::assertSame(401, $app->handle(new HttpRequest('GET', '/ask', ['query' => 'x']))->status);
    }

    public function testMetricsJsonForTheDashboard(): void
    {
        $app = $this->app();
        $app->handle(HttpRequest::json('POST', '/md', ['url' => self::RAW]));
        $app->handle(new HttpRequest('GET', '/nope'));
        $m = self::data($app->handle(new HttpRequest('GET', '/metrics', ['format' => 'json'])));
        self::assertSame(2, $m['requests']);
        self::assertSame(['md' => 1, 'none' => 1], $m['routes']);
        self::assertSame(['200' => 1, '404' => 1], $m['statuses']);
        self::assertSame(1, $m['pages']);
        self::assertSame(2, $m['request_seconds']['count']);
        self::assertSame(0.05, $m['request_seconds']['p50']);
        self::assertArrayHasKey('peak_memory', $m['worker']);
        self::assertFalse($m['worker']['renderer']);
        $health = self::data($app->handle(new HttpRequest('GET', '/monitor/health', [], ['accept' => 'application/json'])));
        self::assertSame('ok', $health['status']);
        // Prometheus text is still the default
        self::assertStringStartsWith('# HELP', $app->handle(new HttpRequest('GET', '/metrics'))->contents());
    }

    public function testAskSearchesPackageDocsAndCode(): void
    {
        $app = $this->app();
        $hits = self::data($app->handle(new HttpRequest('GET', '/ask', ['query' => 'adaptive crawling confidence', 'max_results' => '3'])));
        self::assertArrayHasKey('doc_results', $hits);
        self::assertArrayHasKey('code_results', $hits);
        self::assertNotSame([], $hits['code_results']);
        self::assertLessThanOrEqual(3, count($hits['code_results']));
        self::assertStringContainsString('Adaptive', json_encode($hits['code_results']) ?: '');
        self::assertGreaterThanOrEqual($hits['code_results'][1]['score'] ?? 0, $hits['code_results'][0]['score']);

        $docOnly = self::data($app->handle(new HttpRequest('GET', '/ask', ['context_type' => 'doc'])));
        self::assertSame(['doc_context'], array_keys($docOnly));
        self::assertStringContainsString('PAM Crawl', $docOnly['doc_context']);
        self::assertSame(400, $app->handle(new HttpRequest('GET', '/ask', ['context_type' => 'nope', 'query' => 'x']))->status);
    }

    public function testDocsChunking(): void
    {
        $sections = Docs::sections("# A\nintro\n```\n# not a heading\n```\n## B\nbody");
        self::assertSame(["# A\nintro\n```\n# not a heading\n```", "## B\nbody"], $sections);
        $outline = Docs::outline("<?php\nnamespace X;\n\n/** Does things. */\nfinal class Thing implements Y\n{\n    /** Runs. */\n    public function run(string \$a): int\n    {\n    }\n    private function hidden(): void {}\n}\n");
        self::assertStringContainsString('namespace X;', $outline);
        self::assertStringContainsString("/** Does things. */\nfinal class Thing implements Y", $outline);
        self::assertStringContainsString('public function run(string $a): int;', $outline);
        self::assertStringNotContainsString('hidden', $outline);
    }

    public function testBrowserEndpointsWithoutRendererReturn501WithHint(): void
    {
        if (\Pam\Crawl\Api\Integrations::browser()) {
            self::markTestSkipped('browser plugin installed');
        }
        $app = $this->app();
        foreach (['/screenshot' => ['url' => self::RAW], '/pdf' => ['url' => self::RAW], '/execute_js' => ['url' => self::RAW, 'scripts' => ['1+1']]] as $path => $body) {
            $reply = $app->handle(HttpRequest::json('POST', $path, $body));
            self::assertSame(501, $reply->status, $path);
            self::assertStringContainsString('pam composer require pushinbr/pam-crawl-browser', (string) (self::data($reply)['error'] ?? ''));
        }
    }

    public function testBrowserEndpointsUseTheRenderer(): void
    {
        $app = $this->app(renderer: true);
        $shot = self::data($app->handle(HttpRequest::json('POST', '/screenshot', ['url' => self::RAW, 'screenshot_wait_for' => 1.5])));
        self::assertTrue($shot['success']);
        self::assertSame(base64_encode("\x89PNG\r\n"), $shot['screenshot']);
        self::assertTrue($this->rendered[0]->screenshot);
        self::assertSame(1.5, $this->rendered[0]->delayBeforeReturn);
        // the renderer gets the guard for every request of the page, not only the first URL
        $guard = $this->rendered[0]->extra['urlGuard'] ?? null;
        self::assertInstanceOf(\Closure::class, $guard);
        self::assertArrayHasKey(CURLOPT_PREREQFUNCTION, (array) ($this->rendered[0]->extra['guardCurlOptions'] ?? []));
        $this->expectRefused($guard, 'http://127.0.0.1.nip.io.localhost/');
        $this->expectRefused($guard, 'http://10.0.0.5/admin');

        $pdf = self::data($app->handle(HttpRequest::json('POST', '/pdf', ['url' => self::RAW])));
        self::assertSame(base64_encode('%PDF-1.7 x'), $pdf['pdf']);
        self::assertTrue($this->rendered[1]->pdf);

        $js = self::data($app->handle(HttpRequest::json('POST', '/execute_js', ['url' => self::RAW, 'scripts' => ['21*2', 'document.title']])));
        self::assertSame(['21*2', 'document.title'], $this->rendered[2]->js);
        self::assertSame([42, 'Rendered'], $js['js_execution_result']['results']);
        self::assertTrue($js['success']);
        self::assertStringContainsString('JS ran', $js['markdown']['raw_markdown']);

        self::assertSame(400, $app->handle(HttpRequest::json('POST', '/execute_js', ['url' => self::RAW, 'scripts' => 'x']))->status);
        self::assertSame(400, $app->handle(HttpRequest::json('POST', '/execute_js', ['url' => self::RAW, 'scripts' => []]))->status);
        self::assertSame(400, $app->handle(HttpRequest::json('POST', '/screenshot', ['url' => 'http://127.0.0.1/']))->status);
    }
}
