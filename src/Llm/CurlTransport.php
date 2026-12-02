<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * curl_multi transport: at most `concurrency` requests in flight, connection reuse
 * across calls (one multi handle per transport), hard timeouts and a response size cap.
 */
final class CurlTransport implements Transport
{
    private ?\CurlMultiHandle $multi = null;

    public function __construct(private readonly int $maxResponseBytes = 32 * 1024 * 1024)
    {
    }

    public function send(array $requests, int $concurrency = 4): array
    {
        $concurrency = max(1, $concurrency);
        $multi = $this->multi ??= curl_multi_init();
        $responses = [];
        $queue = array_keys($requests);
        /** @var array<int, array{int, \CurlHandle}> $active handle id => [index, handle] */
        $active = [];
        $bodies = [];
        $headers = [];

        $start = function (int $index) use ($requests, $multi, &$active, &$bodies, &$headers): void {
            $request = $requests[$index];
            $handle = curl_init();
            $id = spl_object_id($handle);
            $bodies[$id] = '';
            $headers[$id] = [];
            $lines = [];
            foreach ($request->headers as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
            $lines[] = 'Expect:';
            if ($request->method !== 'GET') {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
            }
            curl_setopt_array($handle, [
                CURLOPT_URL => $request->url,
                CURLOPT_CUSTOMREQUEST => $request->method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_TIMEOUT_MS => (int) ($request->timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($request->connectTimeout * 1000),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_ENCODING => '',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$headers, $id): int {
                    if (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $headers[$id][strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($h, string $chunk) use (&$bodies, $id): int {
                    if (strlen($bodies[$id]) + strlen($chunk) > $this->maxResponseBytes) {
                        return 0; // abort: response too large
                    }
                    $bodies[$id] .= $chunk;
                    return strlen($chunk);
                },
            ]);
            curl_multi_add_handle($multi, $handle);
            $active[$id] = [$index, $handle];
        };

        while ($queue !== [] && count($active) < $concurrency) {
            $start(array_shift($queue));
        }
        while ($active !== []) {
            do {
                $status = curl_multi_exec($multi, $running);
            } while ($status === CURLM_CALL_MULTI_PERFORM);
            while (($info = curl_multi_info_read($multi)) !== false) {
                $handle = $info['handle'];
                $id = spl_object_id($handle);
                [$index] = $active[$id];
                $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                $error = $info['result'] !== CURLE_OK ? (curl_error($handle) ?: curl_strerror($info['result'])) : null;
                $responses[$index] = new HttpResponse($error !== null ? 0 : $code, $bodies[$id], $headers[$id], $error);
                curl_multi_remove_handle($multi, $handle);
                unset($active[$id], $bodies[$id], $headers[$id]);
                if ($queue !== []) {
                    $start(array_shift($queue));
                }
            }
            if ($active !== [] && curl_multi_select($multi, 1.0) === -1) {
                usleep(1000);
            }
        }
        ksort($responses);
        return array_values($responses);
    }

    public function __destruct()
    {
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
        }
    }
}
