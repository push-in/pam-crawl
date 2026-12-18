<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Server;

use Pam\Crawl\Api\Config;
use Pam\Crawl\Api\Limits;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Crawl;
use Pam\Crawl\Mcp\Server as McpServer;
use Pam\Crawl\Server\App;
use Pam\Crawl\Server\Busy;
use Pam\Crawl\Server\BrowserGuard;
use Pam\Crawl\Server\HttpRequest;
use Pam\Crawl\Server\JobStore;
use Pam\Crawl\Server\Jobs;
use Pam\Crawl\Server\Metrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Offline: every crawl uses raw: HTML, every rejected URL is rejected before any network I/O. */
final class ServerTest extends TestCase
{
    private const string RAW = 'raw:<html><head><title>Doc</title></head><body><article><h1>Title</h1><p>Some paragraph long enough to be kept by the content filter, about crawling.</p></article></body></html>';

    private string $dir;
    private Metrics $metrics;
    private App $app;
    private Jobs $jobs;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pam-crawl-test-' . bin2hex(random_bytes(4));
        $this->app = $this->app();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir . '/jobs');
        @rmdir($this->dir);
    }

    private function app(?string $token = null, ?Limits $limits = null, int $maxRunning = 4, bool $runJobs = true): App
    {
        $service = new Service(new UrlGuard(), $limits ?? new Limits(maxUrls: 3, maxBodyBytes: 4096));
        $this->metrics = new Metrics($this->dir . '/metrics.json');
        @mkdir($this->dir, 0700, true);
        $store = new JobStore($this->dir . '/jobs', maxRunning: $maxRunning);
        $jobs = null;
        $launcher = $runJobs ? static function (string $id) use (&$jobs): void {
            $jobs->run($id);
        } : static function (): void {
        };
        $jobs = $this->jobs = new Jobs($store, $service, $this->metrics, $launcher);
        $service->observer = $this->metrics->page(...);
        return new App($service, $jobs, $this->metrics, $token, new McpServer($service), browser: new BrowserGuard(['api.test']));
    }

    public function testHealthAndIndexAndSchema(): void
    {
        self::assertSame('ok', $this->app->handle(new HttpRequest('GET', '/health'))->data()['status']);
        self::assertSame('pam-crawl', $this->app->handle(new HttpRequest('GET', '/'))->data()['name']);
        $schema = $this->app->handle(new HttpRequest('GET', '/schema'))->data();
        self::assertArrayHasKey('concurrency', $schema['crawler']);
        self::assertSame(3, $schema['limits']['max_urls']);
    }

    public function testRoutingErrors(): void
    {
        self::assertSame(404, $this->app->handle(new HttpRequest('GET', '/nope'))->status);
        $reply = $this->app->handle(new HttpRequest('GET', '/crawl'));
        self::assertSame(405, $reply->status);
        self::assertSame('POST', $reply->headers['allow']);
    }

    public function testBearerToken(): void
    {
        $app = $this->app('s3cret');
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/health'))->status, 'health stays public');
        self::assertSame(401, $app->handle(new HttpRequest('GET', '/schema'))->status);
        self::assertSame(401, $app->handle(new HttpRequest('GET', '/schema', headers: ['authorization' => 'Bearer nope']))->status);
        self::assertSame(200, $app->handle(new HttpRequest('GET', '/schema', headers: ['authorization' => 'Bearer s3cret']))->status);
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function badRequests(): iterable
    {
        yield 'invalid json' => ['/crawl', '{nope', 400, 'Invalid JSON'];
        yield 'array body' => ['/crawl', '[1,2]', 400, 'JSON object'];
        yield 'no urls' => ['/crawl', '{}', 400, 'urls'];
        yield 'urls not list' => ['/crawl', '{"urls":{"a":"https://a.com"}}', 400, 'urls'];
        yield 'too many urls' => ['/crawl', '{"urls":["https://a.com","https://b.com","https://c.com","https://d.com"]}', 400, 'at most 3'];
        yield 'bad scheme' => ['/crawl', '{"urls":["file:///etc/passwd"]}', 400, 'http'];
        yield 'no scheme' => ['/crawl', '{"urls":["example.com"]}', 400, 'http'];
        yield 'loopback' => ['/crawl', '{"urls":["http://127.0.0.1:8080/"]}', 400, 'private'];
        yield 'metadata' => ['/md', '{"url":"http://169.254.169.254/latest/meta-data"}', 400, 'private'];
        yield 'ipv6 loopback' => ['/html', '{"url":"http://[::1]/"}', 400, 'private'];
        yield 'mapped ipv4' => ['/html', '{"url":"http://[::ffff:10.0.0.1]/"}', 400, 'private'];
        yield 'localhost' => ['/md', '{"url":"http://localhost/"}', 400, 'local'];
        yield 'internal tld' => ['/md', '{"url":"http://db.internal/"}', 400, 'local'];
        yield 'decimal ip' => ['/md', '{"url":"http://2130706433/"}', 400, 'local'];
        yield 'md bad filter' => ['/md', '{"url":"' . 'https://example.com' . '","f":"magic"}', 400, 'f must'];
        yield 'md no url' => ['/md', '{"f":"raw"}', 400, 'url is required'];
        yield 'bad options' => ['/crawl', '{"urls":["https://a.com"],"crawler_config":"x"}', 400, 'object'];
        yield 'bad cache mode' => ['/crawl', '{"urls":["https://a.com"],"crawler_config":{"cache_mode":"sometimes"}}', 400, 'cache mode'];
        yield 'extract needs one' => ['/extract', '{"url":"https://a.com"}', 400, 'exactly one'];
        yield 'extract dto' => ['/extract', '{"url":"https://a.com","dto":"stdClass"}', 400, 'not an extraction class'];
        yield 'webhook private' => ['/crawl/job', '{"urls":["https://a.com"],"webhook_config":{"webhook_url":"http://10.1.2.3/h"}}', 400, 'private'];
        yield 'webhook header' => ['/crawl/job', '{"urls":["https://a.com"],"webhook_config":{"webhook_url":"https://a.com/h","webhook_headers":{"X\nY":"1"}}}', 400, 'header'];
    }

    #[DataProvider('badRequests')]
    public function testRequestValidation(string $path, string $body, int $status, string $message): void
    {
        $reply = $this->app->handle(new HttpRequest('POST', $path, headers: ['content-type' => 'application/json'], body: $body));
        self::assertSame($status, $reply->status, $reply->contents());
        self::assertFalse($reply->data()['success']);
        self::assertStringContainsStringIgnoringCase($message, $reply->data()['error']);
    }

    public function testBodyLimit(): void
    {
        $reply = $this->app->handle(new HttpRequest('POST', '/crawl', body: '{"urls":["' . str_repeat('a', 5000) . '"]}'));
        self::assertSame(413, $reply->status);
    }

    public function testCrawlReturnsCrawl4aiShape(): void
    {
        $reply = $this->app->handle(HttpRequest::json('POST', '/crawl', ['urls' => [self::RAW], 'crawler_config' => [
            'type' => 'CrawlerRunConfig', 'params' => ['word_count_threshold' => 1, 'wait_until' => 'networkidle', 'unknown_knob' => 1]]]));
        $data = $reply->data();
        self::assertSame(200, $reply->status, $reply->contents());
        self::assertTrue($data['success']);
        self::assertSame(['unknown_knob'], $data['ignored_options']);
        $r = $data['results'][0];
        self::assertTrue($r['success']);
        self::assertStringContainsString('# Title', $r['markdown']['raw_markdown']);
        self::assertArrayHasKey('fit_markdown', $r['markdown']);
        self::assertSame('Doc', $r['metadata']['title']);
        self::assertArrayNotHasKey('html', $r);
    }

    public function testStreamIsNdjsonEndingWithCompleted(): void
    {
        $reply = $this->app->handle(HttpRequest::json('POST', '/crawl/stream', ['urls' => [self::RAW]]));
        self::assertSame('application/x-ndjson', $reply->headers['content-type']);
        $lines = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", $reply->contents())));
        self::assertCount(2, $lines);
        self::assertTrue($lines[0]['success']);
        self::assertSame(['status' => 'completed'], $lines[1]);
    }

    public function testMarkdownAndHtml(): void
    {
        $doc = str_replace('</article>', '<p>Cooking pasta needs salted boiling water and patience.</p><p>Gardening tips for tomatoes in a sunny spot.</p><p>Bicycles need oil on the chain every month.</p></article>', self::RAW);
        foreach (['raw', 'fit', 'bm25', 'pruning'] as $f) {
            $data = $this->app->handle(HttpRequest::json('POST', '/md', ['url' => $doc, 'f' => $f, 'q' => 'crawling content filter']))->data();
            self::assertTrue($data['success'], $f);
            self::assertSame($f, $data['filter']);
            self::assertStringContainsString('crawling', $data['markdown'], $f);
            if ($f === 'bm25') {
                self::assertStringNotContainsString('Bicycles', $data['markdown']);
            }
        }
        $html = $this->app->handle(HttpRequest::json('POST', '/html', ['url' => self::RAW]))->data();
        self::assertStringContainsString('<h1>Title</h1>', $html['html']);
    }

    public function testCrawlJobLifecycle(): void
    {
        $reply = $this->app->handle(HttpRequest::json('POST', '/crawl/job', ['urls' => [self::RAW]], ['host' => 'api.test']));
        self::assertSame(202, $reply->status);
        $id = $reply->data()['task_id'];
        self::assertMatchesRegularExpression('/^crawl_[0-9a-f]{12}$/', $id);
        $job = $this->app->handle(new HttpRequest('GET', '/crawl/job/' . $id, headers: ['host' => 'api.test']))->data();
        self::assertSame('completed', $job['status']);
        self::assertSame('http://api.test/crawl/job/' . $id, $job['_links']['self']['href']);
        self::assertTrue($job['result']['results'][0]['success']);
        self::assertSame(404, $this->app->handle(new HttpRequest('GET', '/llm/job/' . $id))->status, 'crawl jobs are not llm jobs');
        self::assertSame(404, $this->app->handle(new HttpRequest('GET', '/crawl/job/crawl_000000000000'))->status);
        self::assertSame(404, $this->app->handle(new HttpRequest('GET', '/crawl/job/..%2F..%2Fetc'))->status);
    }

    public function testJobCapacity(): void
    {
        $app = $this->app(maxRunning: 1, runJobs: false);
        self::assertSame(202, $app->handle(HttpRequest::json('POST', '/crawl/job', ['urls' => [self::RAW]]))->status);
        $reply = $app->handle(HttpRequest::json('POST', '/crawl/job', ['urls' => [self::RAW]]));
        self::assertSame(429, $reply->status);
        self::assertSame('5', $reply->headers['retry-after']);
    }

    public function testJobStoreIsBounded(): void
    {
        $store = new JobStore($this->dir . '/bounded', maxJobs: 3, maxRunning: 100);
        $ids = [];
        for ($i = 0; $i < 6; ++$i) {
            $ids[] = $store->create('crawl', ['https://a.com'], [])['task_id'];
            touch($this->dir . '/bounded/' . end($ids) . '.json', time() - 100 + $i);
        }
        self::assertLessThanOrEqual(3, count(glob($this->dir . '/bounded/*.json')));
        self::assertNotNull($store->get(end($ids)));
        $done = $store->finish(end($ids), JobStore::COMPLETED, ['x' => 1]);
        self::assertSame(['x' => 1], $done['result']);
        array_map(unlink(...), glob($this->dir . '/bounded/*.json'));
        rmdir($this->dir . '/bounded');
        $this->expectException(Busy::class);
        $full = new JobStore($this->dir . '/full', maxRunning: 1);
        try {
            $full->create('crawl', [], []);
            $full->create('crawl', [], []);
        } finally {
            array_map(unlink(...), glob($this->dir . '/full/*.json'));
            rmdir($this->dir . '/full');
        }
    }

    public function testMetricsArePrometheusText(): void
    {
        $this->app->handle(HttpRequest::json('POST', '/crawl', ['urls' => [self::RAW]]));
        $text = $this->app->handle(new HttpRequest('GET', '/metrics'))->contents();
        self::assertStringContainsString('# TYPE crawl_pages_total counter', $text);
        self::assertMatchesRegularExpression('/^crawl_pages_total 1$/m', $text);
        self::assertMatchesRegularExpression('/^crawl_http_requests_total\{route="crawl",status="200"\} 1$/m', $text);
        self::assertMatchesRegularExpression('/^crawl_page_latency_seconds_bucket\{le="\+Inf"\} 1$/m', $text);
        self::assertMatchesRegularExpression('/^crawl_page_latency_seconds_count 1$/m', $text);
    }

    public function testMcpOverHttp(): void
    {
        $reply = $this->app->handle(HttpRequest::json('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']]));
        self::assertSame('2025-03-26', $reply->data()['result']['protocolVersion']);
        self::assertArrayHasKey('mcp-session-id', $reply->headers);
        self::assertSame(202, $this->app->handle(HttpRequest::json('POST', '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))->status);
    }

    public function testDeepOptionsAreCapped(): void
    {
        $service = new Service(new UrlGuard(), new Limits(maxPages: 5, maxDepth: 2, maxConcurrency: 4));
        $crawler = $service->crawler(['https://example.com'], ['deep_crawl_strategy' => ['type' => 'BFSDeepCrawlStrategy', 'params' => ['max_depth' => 9, 'max_pages' => 500]], 'semaphore_count' => 99]);
        $plan = (new \ReflectionProperty($crawler, 'plan'))->getValue($crawler);
        self::assertSame(2, $plan->maxDepth);
        self::assertSame(5, $plan->maxPages);
        self::assertSame(4, $crawler->options()->concurrency);
        self::assertNotEmpty($crawler->options()->curlOptions, 'SSRF guard is installed on the transfer');
    }

    public function testGuardIpClassification(): void
    {
        foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
            self::assertTrue(UrlGuard::isPublicIp($ip), $ip);
        }
        foreach (['127.0.0.1', '10.0.0.1', '172.16.5.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '64:ff9b::a00:1'] as $ip) {
            self::assertFalse(UrlGuard::isPublicIp($ip), $ip);
        }
        self::assertSame('http://10.0.0.1/', (new UrlGuard(allowPrivate: true))->check('http://10.0.0.1/'));
        $this->expectException(\InvalidArgumentException::class);
        (new UrlGuard(allowHosts: ['example.com']))->check('https://evil.com/');
    }

    public function testGuardReachesEveryRequestOfARenderedPage(): void
    {
        $crawler = (new UrlGuard(resolver: static fn (string $host): array => ['93.184.215.14']))->protect(Crawl::url('https://example.com/'));
        $guard = $crawler->options()->urlGuard;
        self::assertInstanceOf(\Closure::class, $guard);
        self::assertArrayHasKey(CURLOPT_PREREQFUNCTION, $crawler->options()->curlOptions);
        self::assertStringEndsWith('example.com:443:93.184.215.14', $guard('https://example.com/a.png')[CURLOPT_RESOLVE][0]);
        foreach (['http://127.0.0.1:8080/', 'http://169.254.169.254/latest/meta-data/', 'http://intranet.local/', 'raw:<p>x</p>', 'file:///etc/passwd'] as $refused) {
            try {
                $guard($refused);
                self::fail('the guard let ' . $refused . ' through');
            } catch (\InvalidArgumentException) {
                // refused
            }
        }
        // host lists apply to the page's requests even when private addresses are allowed
        $listed = (new UrlGuard(allowPrivate: true, blockHosts: ['tracker.test']))->protect(Crawl::url('https://example.com/'));
        self::assertSame([], $listed->options()->curlOptions);
        self::assertInstanceOf(\Closure::class, $listed->options()->urlGuard);
        self::assertNull((new UrlGuard(allowPrivate: true))->protect(Crawl::url('https://example.com/'))->options()->urlGuard);
    }

    public function testConfigUnwrapsCrawl4aiSerialization(): void
    {
        $merged = Config::merge(['type' => 'BrowserConfig', 'params' => ['headers' => ['type' => 'dict', 'value' => ['X-A' => '1']]]], ['css_selector' => 'main']);
        self::assertSame(['__type' => 'BrowserConfig', 'headers' => ['X-A' => '1'], 'css_selector' => 'main'], $merged);
        [$crawler] = Config::apply(Crawl::url('https://a.com'), $merged);
        self::assertSame('main', $crawler->options()->selector);
        self::assertSame('1', $crawler->options()->headers['X-A']);
    }
}
