<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Fetch\CrossOrigin;
use Pam\Crawl\Fetch\Redirect;
use Pam\Crawl\Options;

/**
 * Small concurrent HTTP engine for discovery work (crawl4ai seeder `_fetch_head`,
 * `_resolve_head`, mapper probes): curl_multi, a write callback that aborts as soon
 * as `</head>` arrives (or a byte cap), global concurrency, per-host connection cap
 * and real hits-per-second pacing. Bodies are decoded by curl (gzip/br/zstd), so a
 * compressed page costs only the bytes up to its `</head>`.
 *
 * Input is pulled lazily; at most `concurrency` transfers are in flight and each
 * holds at most `maxBytes`, so memory stays flat for any number of URLs.
 *
 * With a URL guard and no proxy, redirects are followed here instead of by curl:
 * every hop goes through the guard (and its pin) before it connects, and the
 * probe's Authorization/Cookie headers stop once the chain leaves the origin.
 */
final class HeadFetcher
{
    private ?\CurlMultiHandle $multi = null;
    private bool $running = false;
    private float $nextStart = 0.0;

    /**
     * @param list<string> $proxies
     * @param array<int, mixed> $curlOptions raw curl options applied to every transfer (last wins)
     * @param (\Closure(string): mixed)|null $urlGuard checks every probe URL before it connects
     *        (throws \InvalidArgumentException to refuse it); an array it returns holds curl options
     *        for that transfer, applied last (Api\UrlGuard::pin() returns CURLOPT_RESOLVE)
     */
    public function __construct(
        public readonly int $concurrency = 10,
        /** null or <= 0: no pacing */
        public readonly ?float $hitsPerSecond = null,
        public readonly float $timeout = 5.0,
        public readonly float $connectTimeout = 5.0,
        public readonly int $perHost = 0,
        public readonly string $userAgent = Options::DEFAULT_USER_AGENT,
        public readonly bool $verifyTls = true,
        public readonly array $proxies = [],
        public readonly array $curlOptions = [],
        public readonly ?\Closure $urlGuard = null,
    ) {
    }

    public static function fromOptions(Options $options, int $concurrency = 10, ?float $hitsPerSecond = null, ?float $timeout = null): self
    {
        return new self(
            max(1, $concurrency),
            $hitsPerSecond,
            $timeout ?? min($options->timeout, 10.0),
            min($options->connectTimeout, $timeout ?? $options->connectTimeout),
            $options->perHost,
            $options->userAgent,
            $options->verifyTls,
            $options->proxies,
            $options->curlOptions,
            $options->urlGuard,
        );
    }

    /**
     * Fetch heads (GET until `</head>`, 64 KB max).
     * @param iterable<string> $urls
     * @return \Generator<int, Probed> in completion order; `$probed->probe->url` is the input URL
     */
    public function heads(iterable $urls): \Generator
    {
        $probes = (static function () use ($urls): \Generator {
            foreach ($urls as $url) {
                yield Probe::head($url);
            }
        })();
        yield from $this->run($probes);
    }

    /** Blocking single request (still honours pacing and timeouts). */
    public function one(Probe|string $probe): Probed
    {
        foreach ($this->run([is_string($probe) ? Probe::head($probe) : $probe]) as $result) {
            return $result;
        }
        throw new \LogicException('HeadFetcher produced no result.');
    }

    /**
     * @param iterable<string|Probe> $items strings are head peeks
     * @return \Generator<int, Probed> in completion order
     */
    public function run(iterable $items): \Generator
    {
        $nested = $this->running;
        $multi = $nested ? self::createMulti() : ($this->multi ??= self::createMulti());
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, $this->concurrency);
        curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, $this->perHost > 0 ? $this->perHost : $this->concurrency);
        $this->running = true;

        $iterator = $items instanceof \Iterator ? $items : (is_array($items) ? new \ArrayIterator($items) : new \IteratorIterator($items));
        $iterator->rewind();
        /** @var array<int, array{Probe, \CurlHandle, ProbeBuffer, float, Probe, int, bool}> $active entry probe, transfer, sink, start, current hop, hops so far, chain left the first origin */
        $active = [];
        $proxy = 0;
        try {
            while (true) {
                // start transfers while there is room and pacing allows
                while (count($active) < $this->concurrency && $iterator->valid()) {
                    $wait = $this->pace();
                    if ($wait > 0) {
                        break;
                    }
                    $item = $iterator->current();
                    $iterator->next();
                    $probe = $item instanceof Probe ? $item : Probe::head(Data::str($item));
                    $scheme = strtolower((string) parse_url($probe->url, PHP_URL_SCHEME));
                    if ($scheme !== 'http' && $scheme !== 'https') {
                        yield new Probed($probe, $probe->url, 0, error: 'unsupported URL', errno: CURLE_URL_MALFORMAT);
                        continue;
                    }
                    $pin = $this->pin($probe->url);
                    if (is_string($pin)) {
                        yield new Probed($probe, $probe->url, 0, error: $pin, errno: CURLE_COULDNT_CONNECT);
                        continue;
                    }
                    $this->reserve();
                    $buffer = new ProbeBuffer($probe);
                    $handle = $this->handle($probe, $buffer, $proxy++, $pin);
                    curl_multi_add_handle($multi, $handle);
                    $active[spl_object_id($handle)] = [$probe, $handle, $buffer, microtime(true), $probe, 0, false];
                }

                if ($active === []) {
                    if (!$iterator->valid()) {
                        return;
                    }
                    usleep((int) max(1000, $this->pace() * 1e6));
                    continue;
                }

                do {
                    $status = curl_multi_exec($multi, $stillRunning);
                } while ($status === CURLM_CALL_MULTI_PERFORM);

                $finished = false;
                while (($info = curl_multi_info_read($multi)) !== false) {
                    $finished = true;
                    $handle = $info['handle'];
                    $id = spl_object_id($handle);
                    if (!isset($active[$id])) {
                        continue;
                    }
                    [$probe, , $buffer, $started, $hop, $redirects, $crossed] = $active[$id];
                    unset($active[$id]);
                    curl_multi_remove_handle($multi, $handle);
                    $next = $this->follow($probe, $hop, $handle, $buffer, (int) $info['result'], $redirects, $started, $crossed);
                    if (is_array($next)) {
                        [$hop, $pin, $crossed, $remaining] = $next;
                        $buffer = new ProbeBuffer($hop);
                        $handle = $this->handle($hop, $buffer, $proxy++, $pin, $crossed, $remaining);
                        curl_multi_add_handle($multi, $handle);
                        $active[spl_object_id($handle)] = [$probe, $handle, $buffer, $started, $hop, $redirects + 1, $crossed];
                        continue;
                    }
                    yield $next ?? $this->result($probe, $handle, $buffer, (int) $info['result'], $started);
                }
                if (!$finished) {
                    $wait = $iterator->valid() && count($active) < $this->concurrency ? max(0.001, $this->pace()) : 0.25;
                    curl_multi_select($multi, min(0.25, $wait));
                }
            }
        } finally {
            foreach ($active as [, $handle]) {
                curl_multi_remove_handle($multi, $handle);
            }
            if (!$nested) {
                $this->running = false;
            }
        }
    }

    /** Without a proxy the guard sees every hop; with one, the proxy resolves the destination. */
    private function guarded(): bool
    {
        return $this->urlGuard !== null && $this->proxies === [];
    }

    /**
     * The guard's curl options for a URL (CURLOPT_RESOLVE pin), or the reason it refuses it.
     * @return array<int, mixed>|string
     */
    private function pin(string $url): array|string
    {
        if ($this->urlGuard === null) {
            return [];
        }
        try {
            $pin = ($this->urlGuard)($url);
        } catch (\InvalidArgumentException $e) {
            return 'blocked by URL guard: ' . $e->getMessage();
        }
        return is_array($pin) ? $pin : [];
    }

    /**
     * Next hop of a guarded redirect chain, checked and pinned before it connects, with whether the
     * chain has left its first origin and the seconds left of the probe's timeout (null: none); a Probed when
     * the chain ends in an error; null when the transfer is the answer.
     * @return array{Probe, array<int, mixed>, bool, ?float}|Probed|null
     */
    private function follow(Probe $probe, Probe $hop, \CurlHandle $handle, ProbeBuffer $buffer, int $code, int $redirects, float $started, bool $crossed): array|Probed|null
    {
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = $buffer->headers['location'][0] ?? null;
        if (!$this->guarded() || !$probe->follow || $probe->connectOnly || $location === null || !Redirect::is($status)
            || !($code === CURLE_OK || ($code === CURLE_WRITE_ERROR && $buffer->stopped))) {
            return null;
        }
        $fail = static fn (string $url, string $error, int $errno): Probed => new Probed(
            $probe, $url, $status, $buffer->headers, '', $error, $errno, microtime(true) - $started, false, (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP),
        );
        if ($redirects >= $probe->maxRedirects) {
            return $fail($hop->url, 'Number of redirects hit maximum amount', CURLE_TOO_MANY_REDIRECTS);
        }
        $url = Redirect::target($hop->url, $location);
        if ($url === null) {
            return $fail($hop->url, 'invalid redirect location', CURLE_URL_MALFORMAT);
        }
        // the hops share the probe's timeout, as one transfer following them would
        $timeout = $probe->timeout ?? $this->timeout;
        $remaining = $timeout > 0 ? $timeout - (microtime(true) - $started) : null;
        if ($remaining !== null && $remaining <= 0) {
            return $fail($hop->url, (string) curl_strerror(CURLE_OPERATION_TIMEDOUT), CURLE_OPERATION_TIMEDOUT);
        }
        $pin = $this->pin($url);
        if (is_string($pin)) {
            return $fail($url, $pin, CURLE_COULDNT_CONNECT);
        }
        $crossed = $crossed || Redirect::crossesOrigin($hop->url, $url);
        $next = $hop->with([
            'url' => $url,
            'method' => Redirect::becomesGet($status, $hop->method) ? 'GET' : $hop->method,
            'headers' => $crossed ? Redirect::withoutCredentials($hop->headers) : $hop->headers,
        ]);
        return [$next, $pin, $crossed, $remaining];
    }

    private static function createMulti(): \CurlMultiHandle
    {
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        return $multi;
    }

    /** Seconds to wait before the next start is allowed (0 = go). */
    private function pace(): float
    {
        if ($this->hitsPerSecond === null || $this->hitsPerSecond <= 0) {
            return 0.0;
        }
        return max(0.0, $this->nextStart - microtime(true));
    }

    private function reserve(): void
    {
        if ($this->hitsPerSecond !== null && $this->hitsPerSecond > 0) {
            $this->nextStart = max($this->nextStart, microtime(true)) + 1.0 / $this->hitsPerSecond;
        }
    }

    /**
     * @param array<int, mixed> $pin the guard's options for this transfer, applied last
     * @param bool $crossed a hop of a chain that left its first origin: no credentials go with it
     * @param float|null $remaining seconds left of the probe's timeout, for a hop
     */
    private function handle(Probe $probe, ProbeBuffer $buffer, int $cursor, array $pin = [], bool $crossed = false, ?float $remaining = null): \CurlHandle
    {
        $timeout = $remaining ?? $probe->timeout ?? $this->timeout;
        $headers = ['accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'accept-language: en-US,en;q=0.9'];
        foreach ($probe->headers as $name => $value) {
            $headers[] = strtolower($name) . ': ' . $value;
        }
        $handle = curl_init();
        $options = [
            CURLOPT_FOLLOWLOCATION => $probe->follow && !$this->guarded(),
            CURLOPT_MAXREDIRS => $probe->maxRedirects,
            CURLOPT_CONNECTTIMEOUT_MS => self::ms(min($this->connectTimeout, $timeout), $remaining !== null),
            CURLOPT_TIMEOUT_MS => self::ms($timeout, $remaining !== null),
            CURLOPT_ENCODING => '',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            CURLOPT_PIPEWAIT => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => $buffer->header(...),
            CURLOPT_WRITEFUNCTION => $buffer->write(...),
            CURLOPT_DNS_CACHE_TIMEOUT => 300,
            CURLOPT_NOSIGNAL => true,
        ];
        if ($probe->url !== '') {
            $options[CURLOPT_URL] = $probe->url; // unset, curl fails with CURLE_URL_MALFORMAT as for ''
        }
        if ($this->userAgent !== '') {
            $options[CURLOPT_USERAGENT] = $this->userAgent; // libcurl sends no User-Agent for '' either
        }
        if ($probe->connectOnly) {
            $options[CURLOPT_CONNECT_ONLY] = true;
        } elseif ($probe->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($probe->method !== 'GET' && $probe->method !== '') {
            $options[CURLOPT_CUSTOMREQUEST] = $probe->method;
        }
        if ($this->proxies !== []) {
            $options[CURLOPT_PROXY] = $this->proxies[$cursor % count($this->proxies)];
        }
        // the guard's options go last: nothing above may replace its address checks; with the
        // guard, run() follows redirects itself so each hop is checked and pinned before it connects
        $options = array_replace($options, $this->curlOptions);
        if ($crossed) {
            // a hop of a chain that left the first origin: drop the credentials as curl would
            $options = CrossOrigin::withoutCredentials($options);
        }
        $options = array_replace($options, $pin);
        if ($this->guarded()) {
            $options[CURLOPT_FOLLOWLOCATION] = false;
        }
        curl_setopt_array($handle, $options);
        return $handle;
    }

    /** Milliseconds for a curl timeout; a hop's leftover never rounds down to 0, which curl reads as no limit. */
    private static function ms(float $seconds, bool $leftover): int
    {
        return $leftover ? max(1, (int) ($seconds * 1000)) : (int) ($seconds * 1000);
    }

    private function result(Probe $probe, \CurlHandle $handle, ProbeBuffer $buffer, int $code, float $started): Probed
    {
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $final = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $error = null;
        if ($code !== CURLE_OK && !($code === CURLE_WRITE_ERROR && $buffer->stopped)) {
            $error = curl_strerror($code) ?? 'transfer failed';
        }
        return new Probed(
            $probe,
            $final !== '' ? $final : $probe->url,
            $status,
            $buffer->headers,
            $buffer->finalBody(),
            $error,
            $error === null ? 0 : $code,
            microtime(true) - $started,
            $buffer->stopped,
            (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP),
        );
    }
}
