<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Options;

/**
 * Streams a (possibly huge) text response line by line. The transfer only
 * advances when the consumer asks for more lines, so a CDX/index dump of
 * millions of rows never sits in memory. Non-2xx answers throw with the HTTP
 * status as the exception code before any line is produced.
 */
final class LineStream
{
    /** @return \Generator<int, string> */
    public static function open(
        string $url,
        float $connectTimeout = 10.0,
        float $maxTime = 300.0,
        float $stallTime = 30.0,
        string $userAgent = Options::DEFAULT_USER_AGENT,
    ): \Generator {
        if ($url === '') {
            throw new \RuntimeException('stream failed: ' . curl_strerror(CURLE_URL_MALFORMAT), 0);
        }
        $buffer = '';
        $status = 0;
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($maxTime * 1000),
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => max(1, (int) $stallTime),
            CURLOPT_ENCODING => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $h, string $chunk) use (&$buffer, &$status): int {
                $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
                if ($status < 200 || $status >= 300) {
                    $buffer .= strlen($buffer) < 4096 ? $chunk : '';
                    return strlen($chunk);
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($userAgent !== '') {
            curl_setopt($handle, CURLOPT_USERAGENT, $userAgent); // libcurl sends no User-Agent for '' either
        }
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $handle);
        $done = false;
        try {
            while (true) {
                if ($status >= 200 && $status < 300) {
                    while (($nl = strpos($buffer, "\n")) !== false) {
                        $line = rtrim(substr($buffer, 0, $nl), "\r");
                        $buffer = substr($buffer, $nl + 1);
                        if ($line !== '') {
                            yield $line;
                        }
                    }
                }
                if ($done) {
                    break;
                }
                do {
                    $code = curl_multi_exec($multi, $running);
                } while ($code === CURLM_CALL_MULTI_PERFORM);
                if (($info = curl_multi_info_read($multi)) !== false) {
                    $done = true;
                    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    if ($info['result'] !== CURLE_OK) {
                        throw new \RuntimeException('stream failed: ' . curl_strerror($info['result']), $status);
                    }
                    if ($status < 200 || $status >= 300) {
                        throw new \RuntimeException('HTTP ' . $status . ': ' . trim(substr($buffer, 0, 200)), $status);
                    }
                    continue;
                }
                if ($running > 0) {
                    curl_multi_select($multi, 0.5);
                }
            }
            $tail = trim($buffer);
            if ($tail !== '') {
                yield $tail;
            }
        } finally {
            curl_multi_remove_handle($multi, $handle);
            curl_multi_close($multi);
        }
    }
}
