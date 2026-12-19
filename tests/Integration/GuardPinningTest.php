<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Integration;

use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Fetch\Fetcher;
use Pam\Crawl\Fetch\IterableSource;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Frontier\ContentRelevanceFilter;
use Pam\Crawl\Frontier\HeadCache;
use Pam\Crawl\Frontier\Scope;
use Pam\Crawl\Frontier\SeoFilter;
use Pam\Crawl\Options;
use Pam\Crawl\Seed\HeadFetcher;
use Pam\Crawl\Seed\Probe;
use Pam\Crawl\Seed\UrlSeeder;
use Pam\Crawl\Server\JobStore;
use Pam\Crawl\Server\Jobs;
use Pam\Crawl\Server\Metrics;
use PHPUnit\Framework\TestCase;

/**
 * The URL guard on real sockets (push-in/pam-team#251): a name that resolves inside gets no TCP
 * connection at all, the transfer connects to the address the guard checked (never to what DNS
 * says later), and every redirect hop is checked before it connects.
 *
 * Connections are counted on a listener this process owns: the kernel completes the handshake
 * of a connection waiting in the backlog, so accepting afterwards counts every connect, even
 * one curl closed before sending a byte.
 */
final class GuardPinningTest extends TestCase
{
    /** @var list<resource> */
    private array $procs = [];
    private string $dir;

    protected function setUp(): void
    {
        if (!function_exists('curl_init') || !defined('CURLOPT_PREREQFUNCTION')) {
            self::markTestSkipped('curl with CURLOPT_PREREQFUNCTION (libcurl 7.80+) needed');
        }
        $this->dir = sys_get_temp_dir() . '/pam-crawl-guard-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            proc_terminate($proc); // the exact php -S process this test started
            proc_close($proc);
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testANameThatResolvesInsideGetsNoConnection(): void
    {
        [$listener, $port] = self::listener();
        $guard = new UrlGuard(resolver: static fn (string $host): array => $host === 'inside.test' ? ['127.0.0.1'] : []);
        $responses = self::fetch($guard->protect(\Pam\Crawl\Crawl::url('http://inside.test:' . $port . '/'))->options(), ['http://inside.test:' . $port . '/']);

        self::assertSame(0, self::connections($listener), 'the guard let a TCP connection reach the internal port');
        self::assertCount(1, $responses);
        self::assertStringContainsString('blocked by URL guard: Host inside.test resolves to a private or reserved address', (string) $responses[0]->error);

        // control: the connected-address check alone (the guard before #251) refuses after connecting
        $before = new Options(retries: 0, curlOptions: $guard->curlOptions() + [CURLOPT_RESOLVE => ['inside.test:' . $port . ':127.0.0.1']]);
        $control = self::fetch($before, ['http://inside.test:' . $port . '/']);
        self::assertNotNull($control[0]->error);
        self::assertSame(1, self::connections($listener), 'the control should connect once (and send nothing)');
    }

    public function testSeedProbesGoThroughTheGuard(): void
    {
        // /seed with extract_head or live_check validates the URLs a sitemap lists through
        // HeadFetcher: an internal one must be refused before it connects (push-in/pam-team#877)
        [$listener, $port] = self::listener();
        $guard = new UrlGuard(resolver: static fn (string $host): array => $host === 'inside.test' ? ['127.0.0.1'] : []);
        $options = $guard->protect(\Pam\Crawl\Crawl::url('https://example.com/'))->options();
        $url = 'http://inside.test:' . $port . '/internal-admin-panel';

        $probed = HeadFetcher::fromOptions($options)->one($url);
        self::assertSame('blocked by URL guard: Host inside.test resolves to a private or reserved address (set CRAWL_ALLOW_PRIVATE=1 to allow).', $probed->error);
        $seeds = UrlSeeder::list([$url], $options)->cache(false)->urls();
        self::assertCount(1, $seeds);
        self::assertNull($seeds[0]->head);
        self::assertFalse($seeds[0]->valid());
        self::assertSame(0, self::connections($listener), 'a seed probe reached the internal port');
    }

    public function testAWebhookToANameThatResolvesInsideIsNotDelivered(): void
    {
        [$listener, $port] = self::listener();
        $guard = new UrlGuard(resolver: static fn (string $host): array => $host === 'inside.test' ? ['127.0.0.1'] : []);
        $jobs = new Jobs(new JobStore($this->dir . '/jobs'), new Service($guard), new Metrics());
        $notify = \Closure::bind(fn (array $hook, array $job) => $this->notify($hook, $job), $jobs, Jobs::class);
        $started = microtime(true);
        $notify(['webhook_url' => 'http://inside.test:' . $port . '/hook'], ['task_id' => 't1', 'type' => 'crawl', 'status' => JobStore::COMPLETED, 'url' => ['https://example.com/']]);

        self::assertLessThan(1.0, microtime(true) - $started, 'a refused webhook must not be retried');
        self::assertSame(0, self::connections($listener), 'the webhook reached the internal port');
    }

    public function testTheTransferUsesThePinnedAddressAndEveryHopIsChecked(): void
    {
        $server = $this->serve();
        [$listener, $internal] = self::listener();
        $checked = [];
        // a stand-in for UrlGuard::pin(): public.test and other.test are "public" (pinned to the
        // test server; neither exists in DNS), inside.test is refused
        $guard = function (string $url) use ($server, &$checked): array {
            $checked[] = $url;
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (!in_array($host, ['public.test', 'other.test'], true)) {
                throw new \InvalidArgumentException("Host {$host} resolves to a private or reserved address.");
            }
            return [CURLOPT_RESOLVE => [$host . ':' . $server . ':127.0.0.1']];
        };
        $options = new Options(retries: 0, urlGuard: $guard, headers: ['Authorization' => 'Bearer t']);
        $public = 'http://public.test:' . $server;
        $other = 'http://other.test:' . $server;
        $inside = 'http://inside.test:' . $internal . '/secret';

        $responses = self::fetch($options, [
            $public . '/page',
            $public . '/redirect?to=' . rawurlencode($other . '/page'),
            $public . '/redirect?to=' . rawurlencode('/page?same=1') . '&status=301',
            $public . '/redirect?to=' . rawurlencode($inside),
        ]);
        $byUrl = [];
        foreach ($responses as $response) {
            $byUrl[$response->request->url] = $response;
        }

        // pinned: neither name resolves, curl connected to the address the guard returned
        $page = $byUrl[$public . '/page'];
        self::assertNull($page->error);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('&quot;host&quot;:&quot;public.test:' . $server . '&quot;', $page->body, 'Host keeps the name');
        self::assertStringContainsString('&quot;authorization&quot;:true', $page->body);

        // a redirect to another host is checked and pinned before it connects; Authorization stays behind
        $moved = $byUrl[$public . '/redirect?to=' . rawurlencode($other . '/page')];
        self::assertNull($moved->error);
        self::assertSame(200, $moved->status);
        self::assertSame($other . '/page', $moved->url);
        self::assertStringContainsString('&quot;host&quot;:&quot;other.test:' . $server . '&quot;', $moved->body);
        self::assertStringContainsString('&quot;authorization&quot;:false', $moved->body);
        self::assertContains($other . '/page', $checked);

        // a relative Location stays on the host, with the original request as the answer's request
        $relative = $byUrl[$public . '/redirect?to=' . rawurlencode('/page?same=1') . '&status=301'];
        self::assertSame(200, $relative->status);
        self::assertSame($public . '/page?same=1', $relative->url);

        // a redirect into the network is refused before any connection
        $refused = $byUrl[$public . '/redirect?to=' . rawurlencode($inside)];
        self::assertSame('redirect blocked by URL guard: Host inside.test resolves to a private or reserved address.', $refused->error);
        self::assertSame($inside, $refused->url);
        self::assertSame(0, self::connections($listener), 'a redirect hop reached the internal port');
    }

    public function testCredentialsInCurlOptionsStayInTheFirstOrigin(): void
    {
        // push-in/pam-team#888: hops followed by hand set curlOptions again; since 0.1.6 a guarded
        // crawl sent Basic/Bearer credentials and cookies from curlOptions to the redirect target
        $server = $this->serve();
        $guard = static fn (string $url): array => [CURLOPT_RESOLVE => [parse_url($url, PHP_URL_HOST) . ':' . $server . ':127.0.0.1']];
        $public = 'http://public.test:' . $server;
        $crossHost = $public . '/redirect?to=' . rawurlencode('http://other.test:' . $server . '/page');
        $samePort = $public . '/redirect?to=' . rawurlencode('/page');
        $credentials = [
            'basic' => [CURLOPT_USERPWD => 'user:s3cret'],
            'username/password' => [CURLOPT_USERNAME => 'user', CURLOPT_PASSWORD => 's3cret'],
            'header' => [CURLOPT_HTTPHEADER => ['Authorization: Bearer tok123', 'Accept: text/html']],
            'bearer' => [CURLOPT_HTTPAUTH => CURLAUTH_BEARER, CURLOPT_XOAUTH2_BEARER => 'tok123'],
        ];
        foreach ($credentials as $label => $curl) {
            $options = new Options(retries: 0, urlGuard: $guard, curlOptions: $curl);
            [$moved, $same] = self::fetch($options, [$crossHost, $samePort]);
            if ($moved->request->url !== $crossHost) {
                [$moved, $same] = [$same, $moved];
            }
            self::assertSame(200, $moved->status, $label);
            self::assertStringContainsString('&quot;host&quot;:&quot;other.test:' . $server . '&quot;', $moved->body, $label);
            self::assertStringContainsString('&quot;authorization&quot;:false', $moved->body, "{$label}: the redirect target got the credential");
            self::assertStringContainsString('&quot;authorization&quot;:true', $same->body, "{$label}: a hop in the same origin keeps it");
        }

        $cookie = self::fetch(new Options(retries: 0, urlGuard: $guard, curlOptions: [CURLOPT_COOKIE => 'session=abc']), [$crossHost])[0];
        self::assertStringContainsString('&quot;cookie&quot;:false', $cookie->body, 'the redirect target got the cookie');

        // CURLOPT_UNRESTRICTED_AUTH asks for them everywhere, as with curl's own redirects
        $unrestricted = new Options(retries: 0, urlGuard: $guard, curlOptions: [CURLOPT_USERPWD => 'user:s3cret', CURLOPT_UNRESTRICTED_AUTH => true]);
        self::assertStringContainsString('&quot;authorization&quot;:true', self::fetch($unrestricted, [$crossHost])[0]->body);
    }

    public function testRedirectRulesMatchCurl(): void
    {
        $server = $this->serve();
        $guard = static fn (string $url): array => [CURLOPT_RESOLVE => [parse_url($url, PHP_URL_HOST) . ':' . $server . ':127.0.0.1']];
        $public = 'http://public.test:' . $server;

        // 303 after a POST: GET without the body; 307 keeps the method and the body
        $post = new Options(retries: 0, urlGuard: $guard);
        $see = self::fetch($post, [$public . '/redirect?status=303'], 'POST', 'a=1')[0];
        self::assertStringContainsString('&quot;method&quot;:&quot;GET&quot;', $see->body);
        self::assertStringContainsString('&quot;body&quot;:&quot;&quot;', $see->body);
        $temporary = self::fetch($post, [$public . '/redirect?status=307'], 'POST', 'a=1')[0];
        self::assertStringContainsString('&quot;method&quot;:&quot;POST&quot;', $temporary->body);
        self::assertStringContainsString('&quot;body&quot;:&quot;a=1&quot;', $temporary->body);

        // maxRedirects counts the hops, like CURLOPT_MAXREDIRS
        $loop = $public . '/redirect?to=' . rawurlencode('/redirect?to=' . rawurlencode('/page'));
        self::assertSame('Number of redirects hit maximum amount', self::fetch(new Options(retries: 0, maxRedirects: 1, urlGuard: $guard), [$loop])[0]->error);
        self::assertSame(200, self::fetch(new Options(retries: 0, maxRedirects: 2, urlGuard: $guard), [$loop])[0]->status);

        // a Location to another scheme is not followed
        $ftp = self::fetch($post, [$public . '/redirect?to=' . rawurlencode('ftp://public.test/x')])[0];
        self::assertSame('invalid redirect location', $ftp->error);
    }

    public function testHeadFetcherChecksEveryRedirectHop(): void
    {
        // /seed (live_check, extract_head) and the head-based filters probe through HeadFetcher:
        // with the guard, curl no longer follows a redirect into the network (push-in/pam-team#880)
        $server = $this->serve();
        [$listener, $internal] = self::listener();
        $guard = self::standIn($server);
        $public = 'http://public.test:' . $server;
        $other = 'http://other.test:' . $server;
        $inside = 'http://127.0.0.1:' . $internal . '/secret'; // reachable unless something refuses it
        $fetcher = new HeadFetcher(timeout: 3.0, connectTimeout: 3.0, urlGuard: $guard, curlOptions: [CURLOPT_FOLLOWLOCATION => true]);
        $auth = ['authorization' => 'Bearer t'];

        $refused = $fetcher->one(new Probe($public . '/redirect?to=' . rawurlencode($inside), headers: $auth));
        self::assertSame('blocked by URL guard: Host 127.0.0.1 resolves to a private or reserved address.', $refused->error);
        self::assertSame($inside, $refused->url);
        self::assertSame(302, $refused->status);
        self::assertFalse($refused->ok());
        $check = $fetcher->one(Probe::check($public . '/redirect?to=' . rawurlencode($inside)));
        self::assertNotNull($check->error);
        self::assertSame(0, self::connections($listener), 'a HeadFetcher redirect hop reached the internal port');

        // another public host: followed, pinned, Authorization left behind
        $moved = $fetcher->one(new Probe($public . '/redirect?to=' . rawurlencode($other . '/page'), headers: $auth));
        self::assertNull($moved->error);
        self::assertSame(200, $moved->status);
        self::assertSame($other . '/page', $moved->url);
        self::assertSame($public . '/redirect?to=' . rawurlencode($other . '/page'), $moved->probe->url, 'the result answers the probe that started the chain');
        self::assertStringContainsString('&quot;host&quot;:&quot;other.test:' . $server . '&quot;', $moved->body);
        self::assertStringContainsString('&quot;authorization&quot;:false', $moved->body);
        // same origin keeps it; a head peek through a redirect still stops at </head>
        $same = $fetcher->one(new Probe($public . '/redirect?to=' . rawurlencode('/page'), headers: $auth));
        self::assertStringContainsString('&quot;authorization&quot;:true', $same->body);
        $head = $fetcher->one(Probe::head($public . '/redirect?to=' . rawurlencode('/page')));
        self::assertSame(200, $head->status);
        self::assertStringEndsWith('</head>', $head->body);

        // not following, hop limit, and a Location curl would not follow
        self::assertSame(302, $fetcher->one(Probe::check($public . '/redirect', follow: false))->status);
        $twice = $public . '/redirect?to=' . rawurlencode('/redirect?to=' . rawurlencode('/page'));
        self::assertSame('Number of redirects hit maximum amount', $fetcher->one(new Probe($twice, maxRedirects: 1))->error);
        self::assertSame(200, $fetcher->one(new Probe($twice, maxRedirects: 2))->status);
        self::assertSame('invalid redirect location', $fetcher->one(new Probe($public . '/redirect?to=' . rawurlencode('ftp://public.test/x')))->error);

        // HEAD stays HEAD through a 303 (curl does the same)
        self::assertSame(200, $fetcher->one(Probe::check($public . '/redirect?status=303'))->status);
    }

    public function testHeadFetcherLeavesCurlOptionCredentialsInTheFirstOrigin(): void
    {
        // with the guard, HeadFetcher follows hops itself and sets curlOptions again on each: the
        // CrossOrigin rule Fetcher applies (push-in/pam-team#888) holds there too (#880). Both
        // engines keep it for the rest of a chain that came back to the first origin
        $server = $this->serve();
        $guard = self::standIn($server);
        $public = 'http://public.test:' . $server;
        $other = 'http://other.test:' . $server;
        $cross = $public . '/redirect?to=' . rawurlencode($other . '/page');
        $same = $public . '/redirect?to=' . rawurlencode('/page');
        $back = $public . '/redirect?to=' . rawurlencode($other . '/redirect?to=' . rawurlencode($public . '/page'));
        $credentials = [
            'USERPWD' => [CURLOPT_USERPWD => 'user:s3cret'],
            'USERNAME/PASSWORD' => [CURLOPT_USERNAME => 'user', CURLOPT_PASSWORD => 's3cret'],
            'XOAUTH2_BEARER' => [CURLOPT_HTTPAUTH => CURLAUTH_BEARER, CURLOPT_XOAUTH2_BEARER => 'tok123'],
            'HTTPHEADER' => [CURLOPT_HTTPHEADER => ['X-Kept: 1', 'Authorization: Bearer tok123', 'Cookie: sid=1']],
            'COOKIE' => [CURLOPT_COOKIE => 'sid=1'],
        ];
        foreach ($credentials as $name => $curlOptions) {
            $field = $name === 'COOKIE' ? 'cookie' : 'authorization';
            $heads = new HeadFetcher(timeout: 3.0, connectTimeout: 3.0, urlGuard: $guard, curlOptions: $curlOptions);
            $body = static fn (string $url): string => $heads->one(Probe::get($url))->body;
            self::assertStringContainsString('&quot;' . $field . '&quot;:true', $body($public . '/page'), $name . ': sent to the first origin');
            self::assertStringContainsString('&quot;' . $field . '&quot;:true', $body($same), $name . ': kept on a same-origin hop');
            $moved = $body($cross);
            self::assertStringContainsString('&quot;host&quot;:&quot;other.test:' . $server . '&quot;', $moved, $name);
            self::assertStringContainsString('&quot;authorization&quot;:false', $moved, $name . ': reached the other host');
            self::assertStringContainsString('&quot;cookie&quot;:false', $moved, $name . ': reached the other host');
            $returned = $body($back);
            self::assertStringContainsString('&quot;host&quot;:&quot;public.test:' . $server . '&quot;', $returned, $name);
            self::assertStringContainsString('&quot;' . $field . '&quot;:false', $returned, $name . ': came back after the chain left the first origin');
            $fetched = self::fetch(new Options(retries: 0, urlGuard: $guard, curlOptions: $curlOptions), [$back])[0]->body;
            self::assertStringContainsString('&quot;' . $field . '&quot;:false', $fetched, 'Fetcher with ' . $name . ': came back after the chain left the first origin');
        }

        // CURLOPT_UNRESTRICTED_AUTH keeps them, as for curl
        $heads = new HeadFetcher(timeout: 3.0, connectTimeout: 3.0, urlGuard: $guard, curlOptions: [CURLOPT_USERPWD => 'user:s3cret', CURLOPT_UNRESTRICTED_AUTH => true]);
        self::assertStringContainsString('&quot;authorization&quot;:true', $heads->one(Probe::get($cross))->body);
    }

    public function testRedirectHopsShareTheTimeout(): void
    {
        // each hop a guarded engine follows itself got a full timeout: a chain could take
        // (maxRedirects + 1) times as long as one transfer following it (push-in/pam-team#880)
        $server = $this->serve();
        $guard = self::standIn($server);
        $chain = '/page';
        for ($i = 0; $i < 3; ++$i) {
            $chain = '/redirect?sleep=500&to=' . rawurlencode($chain);
        }
        $url = 'http://public.test:' . $server . $chain; // 1.5 s of hops, 0.5 s each

        $started = microtime(true);
        $probed = (new HeadFetcher(timeout: 1.0, connectTimeout: 1.0, urlGuard: $guard))->one(Probe::get($url));
        self::assertSame(CURLE_OPERATION_TIMEDOUT, $probed->errno, (string) $probed->error);
        self::assertLessThan(1.4, microtime(true) - $started, 'HeadFetcher hops each got a full timeout');
        usleep(600_000); // let php -S finish the hop curl gave up on

        $started = microtime(true);
        $response = self::fetch(new Options(retries: 0, timeout: 1.0, connectTimeout: 1.0, urlGuard: $guard), [$url])[0];
        self::assertSame('Timeout was reached', $response->error);
        self::assertLessThan(1.4, microtime(true) - $started, 'Fetcher hops each got a full timeout');
        usleep(600_000);

        // with time to spare the chain still completes
        self::assertSame(200, (new HeadFetcher(timeout: 3.0, connectTimeout: 3.0, urlGuard: $guard))->one(Probe::get($url))->status);
    }

    public function testHeadFiltersInAGuardedCrawlPeekThroughTheGuard(): void
    {
        // SeoFilter / ContentRelevanceFilter peek at the <head> of every discovered link: in a
        // guarded crawl those peeks must go through the guard too (push-in/pam-team#880)
        $server = $this->serve();
        [$listener, $internal] = self::listener();
        $guard = self::standIn($server);
        $public = 'http://public.test:' . $server;
        $inside = 'http://127.0.0.1:' . $internal . '/internal-api'; // reachable unless something refuses it
        $start = $public . '/links?' . http_build_query(['to' => [$inside, $public . '/redirect?to=' . rawurlencode($inside), $public . '/page']]);

        foreach ([new SeoFilter(threshold: 0.0), new ContentRelevanceFilter('page', threshold: 0.0)] as $filter) {
            $crawl = \Pam\Crawl\Crawl::url($start)->retries(0)->urlGuard($guard)->depth(1)->scope(Scope::Anywhere)->filterUrls($filter);
            $urls = array_map(static fn ($page): string => $page->url, $crawl->all());
            self::assertSame(0, self::connections($listener), $filter::class . ': a head peek reached the internal port');
            self::assertContains($public . '/page', $urls, $filter::class . ': the public link is still peeked and crawled');
            self::assertNotContains($inside, $urls);
        }
        // the filters keep a HeadCache they were given
        $own = new HeadCache();
        $filter = new SeoFilter(heads: $own);
        self::assertSame($filter, $filter->forCrawl(new Options(urlGuard: $guard)));
        $default = new SeoFilter();
        self::assertNotSame($default, $bound = $default->forCrawl(new Options(urlGuard: $guard)));
        self::assertSame($bound, $bound->forCrawl(new Options()), 'a bound filter stays bound');
    }

    /** A stand-in for UrlGuard::pin(): public.test and other.test are pinned to the test server, anything else is refused. */
    private static function standIn(int $server): \Closure
    {
        return static function (string $url) use ($server): array {
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (!in_array($host, ['public.test', 'other.test'], true)) {
                throw new \InvalidArgumentException("Host {$host} resolves to a private or reserved address.");
            }
            return [CURLOPT_RESOLVE => [$host . ':' . $server . ':127.0.0.1']];
        };
    }

    /**
     * @param list<string> $urls
     * @return list<Response>
     */
    private static function fetch(Options $options, array $urls, string $method = 'GET', ?string $body = null): array
    {
        return iterator_to_array((new Fetcher($options))->run(new IterableSource($urls, $method, $body)), false);
    }

    /** @return array{resource, int} a listening socket that never accepts by itself, and its port */
    private static function listener(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, $error);
        $name = (string) stream_socket_get_name($socket, false);
        return [$socket, (int) substr($name, strrpos($name, ':') + 1)];
    }

    /** @param resource $listener */
    private static function connections($listener): int
    {
        $count = 0;
        while (($client = @stream_socket_accept($listener, 0.2)) !== false) {
            fclose($client);
            ++$count;
        }
        return $count;
    }

    /** Starts `php -S` with the guard router on a free port; returns the port. */
    private function serve(): int
    {
        $php = self::php();
        if ($php === null) {
            self::markTestSkipped('php CLI with the built-in server needed');
        }
        [$probe, $port] = self::listener();
        fclose($probe);
        $router = dirname(__DIR__) . '/fixtures/guard-router.php';
        $env = array_filter(getenv(), static fn (string $k): bool => !in_array($k, ['PHPRC', 'PHP_INI_SCAN_DIR', 'PHP_CLI_SERVER_WORKERS'], true) && !str_starts_with($k, 'PAM_'), ARRAY_FILTER_USE_KEY);
        $log = $this->dir . '/router.log';
        $proc = proc_open([$php, '-S', '127.0.0.1:' . $port, $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname($router), $env);
        self::assertIsResource($proc);
        $this->procs[] = $proc;
        for ($i = 0; $i < 100; ++$i) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return $port;
            }
            usleep(50_000);
        }
        self::fail('php -S did not start: ' . (string) @file_get_contents($log));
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
}
