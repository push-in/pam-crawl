<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

use Pam\Crawl\Cache\Cache;
use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Cache\CachedEntry;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;

/**
 * Concurrent HTTP engine on curl_multi: HTTP/2 multiplexing, keep-alive,
 * br/zstd/gzip, per-host limits and politeness delay, adaptive back-off on
 * 429/503, retries with Retry-After, robots.txt and conditional revalidation.
 *
 * Memory stays bounded: at most `concurrency` bodies are in flight and the
 * source is pulled lazily (look-ahead of a few requests per free slot).
 */
final class Fetcher
{
    private const array RETRY_STATUS = [408, 425, 429, 500, 502, 503, 504];
    private const array REDIRECT_STATUS = [301, 302, 303, 307, 308];

    /** @var \CurlMultiHandle|null kept across runs so a PAM worker reuses warm connections */
    private static ?\CurlMultiHandle $sharedMulti = null;

    /** @var array<string, Robots> */
    private static array $robotsByAgent = [];
    /** @var array<string, HostState> */
    private array $hosts = [];
    /** @var array<int, array{Request, \CurlHandle, Buffer, ?CachedEntry}> */
    private array $active = [];
    private int $queued = 0;
    private int $proxyCursor = 0;
    private ?\CurlShareHandle $share = null;
    private readonly Robots $robots;
    /**
     * With a URL guard and no proxy, every transfer, redirect hops included, goes through the
     * guard first and connects only where it allows (UrlGuard::pin() returns CURLOPT_RESOLVE);
     * redirects are followed here instead of by curl, so each hop is checked before it connects.
     */
    private readonly bool $guarded;

    public function __construct(
        private readonly Options $options,
        private readonly ?Cache $cache = null,
    ) {
        $this->guarded = $options->urlGuard !== null && $options->proxies === [];
        // robots.txt rules survive across crawls in a persistent PAM worker (TTL inside Robots)
        $this->robots = self::$robotsByAgent[$options->userAgent] ??= new Robots($options->userAgent);
        if (count(self::$robotsByAgent) > 16) {
            self::$robotsByAgent = [$options->userAgent => $this->robots];
        }
    }

    /** @return \Generator<int, Response> */
    public function run(Source $source): \Generator
    {
        $multi = self::$sharedMulti ??= self::createMulti();
        curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, $this->options->perHost);
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, max($this->options->concurrency, 1));

        try {
            while (true) {
                // 1) pull lazily while there is room in the look-ahead window;
                //    a deep crawl may have pushed new links while we were suspended
                $lookahead = $this->options->concurrency * 2;
                $drained = false;
                while ($this->queued < $lookahead) {
                    $request = $source->next();
                    if ($request === null) {
                        $drained = true;
                        break;
                    }
                    $immediate = $this->admit($request);
                    if ($immediate !== null) {
                        yield $immediate;
                    }
                }

                // 2) dispatch ready requests into free slots
                foreach ($this->dispatch($multi) as $immediate) {
                    yield $immediate;
                }

                if ($this->active === [] && $this->queued === 0) {
                    if ($drained) {
                        return;
                    }
                    continue;
                }

                // 3) drive transfers
                if ($this->active !== []) {
                    do {
                        $status = curl_multi_exec($multi, $running);
                    } while ($status === CURLM_CALL_MULTI_PERFORM);
                }

                $finished = false;
                while (($info = curl_multi_info_read($multi)) !== false) {
                    $finished = true;
                    foreach ($this->complete($multi, $info['handle'], $info['result']) as $response) {
                        yield $response;
                    }
                }

                if (!$finished) {
                    $this->wait($multi);
                }
            }
        } finally {
            foreach ($this->active as [, $handle]) {
                curl_multi_remove_handle($multi, $handle);
            }
            $this->active = [];
        }
    }

    /**
     * Inside a PAM request Fiber, yield to the runtime scheduler instead of blocking
     * the worker in select(), so other requests on the same worker keep running.
     */
    private function wait(\CurlMultiHandle $multi): void
    {
        $wait = $this->waitTime();
        if (self::cooperative()) {
            if ($this->active !== [] && curl_multi_select($multi, 0.0) > 0) {
                return;
            }
            \Pam\Async\delay(min($wait, 0.005));
            return;
        }
        if ($this->active !== []) {
            curl_multi_select($multi, $wait);
        } else {
            usleep((int) ($wait * 1e6));
        }
    }

    private static function cooperative(): bool
    {
        static $available = null;
        $available ??= class_exists(\Pam\Async\NativeOperation::class) && function_exists('Pam\Async\delay');
        return $available && \Fiber::getCurrent() !== null && \Pam\Async\NativeOperation::available();
    }

    private static function cookieShare(): \CurlShareHandle
    {
        $share = curl_share_init();
        curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);
        curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
        return $share;
    }

    /**
     * Drop process-wide handles. Call in a forked child: a curl multi handle
     * inherited from the parent shares its sockets and must not be reused.
     */
    public static function resetShared(): void
    {
        self::$sharedMulti = null;
        self::$robotsByAgent = [];
    }

    private static function createMulti(): \CurlMultiHandle
    {
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        return $multi;
    }

    /** Queue a request, answering immediately from cache or robots when possible. */
    private function admit(Request $request): ?Response
    {
        if (str_starts_with($request->url, 'raw:')) {
            // crawl4ai "raw:" URLs: the HTML itself, optionally with a base URL in meta
            $html = (string) preg_replace('#^raw:(//)?#', '', $request->url);
            $base = is_string($request->meta['baseUrl'] ?? null) ? $request->meta['baseUrl'] : 'about:blank';
            return new Response($request, $base, 200, ['content-type' => ['text/html; charset=utf-8']], $html, 0.0);
        }
        $scheme = strtolower((string) parse_url($request->url, PHP_URL_SCHEME));
        if ($scheme === 'file') {
            if (!$this->options->allowFiles) {
                return Response::failed($request, 'file:// URLs are disabled (Options::allowFiles)');
            }
            $path = rawurldecode((string) parse_url($request->url, PHP_URL_PATH));
            $body = is_file($path) && is_readable($path) ? file_get_contents($path, length: max(0, $this->options->maxBytes)) : false;
            if ($body === false) {
                return Response::failed($request, 'file not readable', 404);
            }
            $type = preg_match('/\.x?html?$/i', $path) ? 'text/html' : (mime_content_type($path) ?: 'application/octet-stream');
            return new Response($request, $request->url, 200, ['content-type' => [$type]], $body, 0.0);
        }
        if ($scheme !== 'http' && $scheme !== 'https') {
            return Response::failed($request, 'unsupported URL scheme');
        }
        $host = $request->host();
        if ($host === '') {
            return Response::failed($request, 'invalid URL');
        }

        if ($this->cache !== null && $request->method === 'GET') {
            $entry = $this->options->cacheMode->reads() ? $this->cache->get($request->url) : null;
            if ($entry !== null && ($entry->age() < $this->options->cacheTtl || $this->options->cacheMode === CacheMode::ReadOnly)) {
                return $entry->toResponse($request);
            }
            if ($this->options->cacheMode === CacheMode::ReadOnly) {
                return Response::failed($request, 'not in cache (read-only mode)');
            }
            if ($entry !== null) {
                $request = new Request($request->url, $request->method, $request->body, $request->headers + $entry->validators(), $request->depth, $request->parent, $request->score, $request->meta + ['cached' => $entry]);
            }
        }

        $state = $this->hosts[$host] ??= new HostState($this->options->perHost, $this->options->delay, $this->options->jitter);
        $state->queue->enqueue($request);
        ++$this->queued;
        return null;
    }

    /** @return \Generator<int, Response> */
    private function dispatch(\CurlMultiHandle $multi): \Generator
    {
        $now = microtime(true);
        foreach ($this->hosts as $host => $state) {
            if (count($this->active) >= $this->options->concurrency) {
                return;
            }
            if ($this->options->respectRobots && !$state->robotsChecked && $this->robots->known($host)) {
                $state->robotsChecked = true;
                $crawlDelay = $this->robots->crawlDelay($host);
                if ($crawlDelay !== null) {
                    $state->delay = max($state->delay, min($crawlDelay, 30.0));
                }
            }
            if ($this->options->respectRobots && !$state->robotsChecked) {
                if (!$state->robotsInFlight) {
                    $state->robotsInFlight = true;
                    $sample = $state->queue->isEmpty() ? null : $state->queue->bottom();
                    if ($sample !== null) {
                        $base = parse_url($sample->url, PHP_URL_SCHEME) . '://' . (string) parse_url($sample->url, PHP_URL_HOST)
                            . (($port = parse_url($sample->url, PHP_URL_PORT)) ? ':' . $port : '');
                        $robots = new Request($base . '/robots.txt', meta: ['robots' => $host]);
                        $pin = $this->guard($robots->url);
                        if (is_array($pin)) {
                            $this->start($multi, $robots, null, $pin);
                        } else {
                            // the guard refuses the host: its requests fail on their own below
                            $state->robotsChecked = true;
                            $state->robotsInFlight = false;
                        }
                    }
                }
                continue;
            }
            while ($state->ready($now) && count($this->active) < $this->options->concurrency) {
                /** @var Request $request */
                $request = $state->queue->dequeue();
                --$this->queued;
                if ($request->notBefore > $now) {
                    $state->queue->enqueue($request);
                    ++$this->queued;
                    break;
                }
                if ($this->options->respectRobots && !$this->robots->allowed($host, $request->url)) {
                    yield Response::failed($request, 'blocked by robots.txt');
                    continue;
                }
                $pin = $this->guard($request->url);
                if (is_string($pin)) {
                    yield new Response($this->origin($request), $request->url, 0, [], '', self::hopElapsed($request), $pin);
                    continue;
                }
                $state->begin($now);
                $cached = $request->meta['cached'] ?? null;
                $this->start($multi, $request, $cached instanceof CachedEntry ? $cached : null, $pin);
            }
            if ($state->idle()) {
                unset($this->hosts[$host]);
            }
        }
    }

    /**
     * The guard's per-transfer curl options for $url ([] without a guard), or the reason it
     * refuses the URL.
     *
     * @return array<int, mixed>|string
     */
    private function guard(string $url): array|string
    {
        if (!$this->guarded || $this->options->urlGuard === null) {
            return [];
        }
        try {
            $options = ($this->options->urlGuard)($url);
        } catch (\InvalidArgumentException $e) {
            return 'blocked by URL guard: ' . $e->getMessage();
        }
        return is_array($options) ? $options : [];
    }

    /** @param array<int, mixed> $pin the guard's options for this transfer, applied last */
    private function start(\CurlMultiHandle $multi, Request $request, ?CachedEntry $cached, array $pin = []): void
    {
        $o = $this->options;
        $buffer = new Buffer($o->maxBytes, isset($request->meta['robots']) ? [] : $o->acceptTypes, isset($request->meta['robots']) ? null : $o->downloadsPath, $o->maxDownloadBytes, $request->url, $this->guarded);
        $handle = curl_init();
        $userAgent = $o->userAgents !== [] ? $o->userAgents[mt_rand(0, count($o->userAgents) - 1)] : $o->userAgent;
        $headers = UserAgent::headers($userAgent);
        foreach ($o->headers + $request->headers as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        $crossOrigin = ($request->meta['crossOrigin'] ?? false) === true;
        if ($crossOrigin) {
            unset($headers['authorization'], $headers['cookie']);
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_FOLLOWLOCATION => !$this->guarded,
            CURLOPT_MAXREDIRS => $o->maxRedirects,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($o->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($o->timeout * 1000),
            CURLOPT_ENCODING => '',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            CURLOPT_PIPEWAIT => true,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_SSL_VERIFYPEER => $o->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $o->verifyTls ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => $buffer->header(...),
            CURLOPT_WRITEFUNCTION => $buffer->write(...),
            CURLOPT_DNS_CACHE_TIMEOUT => 300,
            CURLOPT_CERTINFO => $o->certificate,
        ];
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }
        if ($request->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($o->cookies !== [] && !$crossOrigin) {
            $options[CURLOPT_COOKIE] = implode('; ', array_map(
                static fn (string $k, string $v): string => $k . '=' . $v,
                array_keys($o->cookies),
                $o->cookies,
            ));
        }
        if ($o->cookieJar !== null) {
            $options[CURLOPT_SHARE] = $this->share ??= self::cookieShare();
            $options[CURLOPT_COOKIEFILE] = $o->cookieJar !== '' && is_file($o->cookieJar) ? $o->cookieJar : '';
            if ($o->cookieJar !== '') {
                $options[CURLOPT_COOKIEJAR] = $o->cookieJar;
            }
        }
        if ($o->proxies !== []) {
            $options[CURLOPT_PROXY] = $o->proxies[$this->proxyCursor++ % count($o->proxies)];
        }
        if ($o->curlOptions !== []) {
            $options = array_replace($options, $o->curlOptions);
        }
        if ($crossOrigin) {
            // a hop followed by hand sets curlOptions again: drop their credentials as curl would
            $options = CrossOrigin::withoutCredentials($options);
        }
        if ($pin !== []) {
            $options = array_replace($options, $pin);
        }
        if ($this->guarded) {
            $options[CURLOPT_FOLLOWLOCATION] = false; // hops go through the guard in complete()
        }
        curl_setopt_array($handle, $options);
        curl_multi_add_handle($multi, $handle);
        $this->active[spl_object_id($handle)] = [$request, $handle, $buffer, $cached];
    }

    /** @return list<Response> */
    private function complete(\CurlMultiHandle $multi, \CurlHandle $handle, int $result): array
    {
        $id = spl_object_id($handle);
        [$request, , $buffer, $cached] = $this->active[$id];
        unset($this->active[$id]);
        curl_multi_remove_handle($multi, $handle);

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $elapsed = curl_getinfo($handle, CURLINFO_TOTAL_TIME_T) / 1e6;
        $ttfb = curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME_T) / 1e6;
        $finalUrl = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $version = match (curl_getinfo($handle, CURLINFO_HTTP_VERSION)) {
            CURL_HTTP_VERSION_2_0 => '2', CURL_HTTP_VERSION_1_1 => '1.1', CURL_HTTP_VERSION_1_0 => '1.0', default => '',
        };
        $ip = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        $error = null;
        if ($result !== CURLE_OK) {
            $error = $buffer->abortReason ?? curl_strerror($result);
        }
        $buffer->finish($error === null);
        $certificate = null;
        if ($this->options->certificate) {
            $chain = curl_getinfo($handle, CURLINFO_CERTINFO);
            $certificate = isset($chain[0]['Cert']) ? $chain[0]['Cert'] : null;
        }
        unset($handle);

        // robots.txt bookkeeping
        if (is_string($request->meta['robots'] ?? null)) {
            $host = $request->meta['robots'];
            $this->robots->load($host, $error === null && $status >= 200 && $status < 300 ? $buffer->body : '', $status);
            if (isset($this->hosts[$host])) {
                $state = $this->hosts[$host];
                $state->robotsChecked = true;
                $state->robotsInFlight = false;
                $crawlDelay = $this->robots->crawlDelay($host);
                if ($crawlDelay !== null) {
                    $state->delay = max($state->delay, min($crawlDelay, 30.0));
                }
            }
            return [];
        }

        $host = $request->host();
        $state = $this->hosts[$host] ??= new HostState($this->options->perHost, $this->options->delay, $this->options->jitter);
        $state->end();

        $retryable = $buffer->abortReason === null && (
            $error !== null
            || in_array($status, self::RETRY_STATUS, true)
        );
        if ($retryable && $request->attempt < $this->options->retries) {
            ++$request->attempt;
            $wait = min(30.0, 0.5 * (2 ** $request->attempt) + mt_rand(0, 250) / 1000);
            $retryAfter = $buffer->headers['retry-after'][0] ?? null;
            if ($retryAfter !== null) {
                $wait = min(60.0, is_numeric($retryAfter) ? (float) $retryAfter : max(0.0, (float) (strtotime($retryAfter) - time())));
            }
            if ($status === 429 || $status === 503) {
                $state->throttle($wait);
            }
            $request->notBefore = microtime(true) + $wait;
            $state->queue->enqueue($request);
            ++$this->queued;
            return [];
        }

        if ($status === 304 && $cached !== null) {
            $this->cache?->touch($request->url);
            return [$cached->toResponse($request)];
        }

        $elapsed += self::hopElapsed($request);
        if ($this->guarded && $error === null && self::isRedirect($status) && isset($buffer->headers['location'][0])) {
            $redirects = is_int($request->meta['redirects'] ?? null) ? $request->meta['redirects'] : 0;
            if ($redirects >= $this->options->maxRedirects) {
                return [new Response($this->origin($request), $request->url, $status, $buffer->headers, '', $elapsed, 'Number of redirects hit maximum amount', false, $version, $ip, $ttfb)];
            }
            $next = $this->redirect($request, $status, $buffer->headers['location'][0], $redirects + 1, $elapsed);
            if ($next === null) {
                return [new Response($this->origin($request), $request->url, $status, $buffer->headers, '', $elapsed, 'invalid redirect location', false, $version, $ip, $ttfb)];
            }
            $pin = $this->guard($next->url);
            if (is_string($pin)) {
                return [new Response($this->origin($request), $next->url, $status, $buffer->headers, '', $elapsed, 'redirect ' . $pin, false, $version, $ip, $ttfb)];
            }
            ($this->hosts[$next->host()] ??= new HostState($this->options->perHost, $this->options->delay, $this->options->jitter))->begin(microtime(true));
            $this->start($multi, $next, null, $pin);
            return [];
        }

        $response = new Response($this->origin($request), $finalUrl !== '' ? $finalUrl : $request->url, $status, $buffer->headers, $buffer->body, $elapsed, $error, false, $version, $ip, $ttfb, $buffer->file, $certificate);
        if ($this->cache !== null && $error === null && $buffer->file === null && $request->method === 'GET' && $this->options->cacheMode->writes() && $status >= 200 && $status < 400) {
            $this->cache->put($response);
        }
        return [$response];
    }

    /** @internal */
    public static function isRedirect(int $status): bool
    {
        return in_array($status, self::REDIRECT_STATUS, true);
    }

    /**
     * The next hop of a redirect, as curl builds it: 303 (and 301/302 after a POST) turn into a
     * GET without a body; once the chain leaves the original scheme, host or port, start() no
     * longer sends Authorization or cookies.
     */
    private function redirect(Request $request, int $status, string $location, int $redirects, float $elapsed): ?Request
    {
        $url = Url::resolve($request->url, trim($location));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (($scheme !== 'http' && $scheme !== 'https') || (string) parse_url($url, PHP_URL_HOST) === '') {
            return null;
        }
        $method = $request->method;
        $body = $request->body;
        $headers = $request->headers;
        if (($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST')) {
            $method = 'GET';
            $body = null;
            $headers = array_filter($headers, static fn (string $name): bool => !in_array(strtolower($name), ['content-type', 'content-length'], true), ARRAY_FILTER_USE_KEY);
        }
        $crossOrigin = ($request->meta['crossOrigin'] ?? false) === true
            || strtolower((string) parse_url($url, PHP_URL_HOST)) !== $request->host()
            || $scheme !== strtolower((string) parse_url($request->url, PHP_URL_SCHEME))
            || (int) (parse_url($url, PHP_URL_PORT) ?? 0) !== (int) (parse_url($request->url, PHP_URL_PORT) ?? 0);
        $meta = $request->meta;
        unset($meta['cached']);
        $meta = ['origin' => $meta['origin'] ?? $request, 'redirects' => $redirects, 'elapsed' => $elapsed, 'crossOrigin' => $crossOrigin] + $meta;
        return new Request($url, $method, $body, $headers, $request->depth, $request->parent, $request->score, $meta);
    }

    /** Seconds the earlier hops of a redirect chain took. */
    private static function hopElapsed(Request $request): float
    {
        $elapsed = $request->meta['elapsed'] ?? 0.0;
        return is_float($elapsed) ? $elapsed : 0.0;
    }

    /** The request that started a redirect chain: a hop's response answers it. */
    private function origin(Request $request): Request
    {
        $origin = $request->meta['origin'] ?? null;
        return $origin instanceof Request ? $origin : $request;
    }

    private function waitTime(): float
    {
        $now = microtime(true);
        $next = 0.25;
        foreach ($this->hosts as $state) {
            $next = min($next, max(0.001, $state->readyAt() - $now));
        }
        return $next;
    }
}
