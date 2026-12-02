<?php

declare(strict_types=1);

namespace Pam\Crawl\Embedded;

use Dom\HTMLDocument;

/**
 * Tier T1: the data JavaScript apps ship inside the HTML, read without running JS.
 * Covers Next.js (pages + app router flight data), Nuxt 2/3, Remix, Gatsby,
 * Apollo/Redux/initial-state globals, Shopify/analytics JSON, JSON-LD and any
 * <script type="application/json">.
 */
final class Hydration
{
    private const array GLOBALS = [
        '__INITIAL_STATE__', '__PRELOADED_STATE__', '__APOLLO_STATE__', '__NUXT__', '__REDUX_STATE__',
        '__INITIAL_DATA__', '__DATA__', '__STATE__', '__remixContext', '__staticRouterHydrationData',
        '__SERVER_DATA__', '__APP_STATE__', '__BOOTSTRAP__', '__CONTEXT__', 'ytInitialData', 'ytInitialPlayerResponse',
        '__PRELOADED_QUERIES__', '__RELAY_STORE__', '__ROUTER_DATA__', '__FRONTITY_CONNECT_STATE__',
    ];

    /** @return array<string, mixed> source name => decoded data */
    public static function extract(HTMLDocument $doc): array
    {
        $found = [];
        $flight = '';
        foreach ($doc->querySelectorAll('script') as $script) {
            $type = strtolower(trim((string) $script->getAttribute('type')));
            $id = (string) $script->getAttribute('id');
            $code = $script->textContent ?? '';
            if ($code === '' || strlen($code) > 20_000_000) {
                continue;
            }
            if ($type === 'application/ld+json') {
                continue; // exposed separately as Page::$jsonLd
            }
            if ($type === 'application/json' || $type === 'text/x-magento-init' || ($id !== '' && str_contains($type, 'json'))) {
                $data = json_decode(trim($code), true);
                if ($data !== null) {
                    $key = match (true) {
                        $id === '__NEXT_DATA__' => 'next',
                        $id === '__NUXT_DATA__' => 'nuxt',
                        $id !== '' => $id,
                        default => 'json' . count($found),
                    };
                    $found[$key] = $key === 'nuxt' ? Devalue::revive($data) : $data;
                }
                continue;
            }
            if ($type !== '' && !str_contains($type, 'javascript') && $type !== 'module') {
                continue;
            }
            // Next.js app router streams RSC "flight" payloads through self.__next_f.push([1,"..."])
            if (str_contains($code, '__next_f.push')) {
                if (preg_match_all('/__next_f\.push\(\[\s*1\s*,\s*("(?:[^"\\\\]|\\\\.)*")\s*\]\)/s', $code, $m)) {
                    foreach ($m[1] as $chunk) {
                        $decoded = json_decode($chunk);
                        $flight .= is_scalar($decoded) ? (string) $decoded : '';
                    }
                }
                continue;
            }
            foreach (self::GLOBALS as $global) {
                $pos = strpos($code, $global);
                if ($pos === false) {
                    continue;
                }
                $data = self::assignedValue($code, $pos + strlen($global));
                if ($data !== null) {
                    $found[trim($global, '_')] = $data;
                }
            }
        }
        if ($flight !== '') {
            $found['nextFlight'] = Flight::parse($flight);
        }
        return $found;
    }

    /** Read `= {...}` / `= JSON.parse("...")` after a global name, without executing anything. */
    private static function assignedValue(string $code, int $offset): mixed
    {
        if (!preg_match('/\G\s*["\']?\]?\s*=\s*/A', $code, $m, 0, $offset)) {
            return null;
        }
        $start = $offset + strlen($m[0]);
        if (preg_match('/\GJSON\.parse\(\s*(["\'])/A', $code, $p, 0, $start)) {
            $literal = Scanner::stringLiteral($code, $start + strlen($p[0]) - 1);
            return $literal === null ? null : json_decode($literal, true);
        }
        $json = Scanner::balanced($code, $start);
        if ($json === null) {
            return null;
        }
        $data = json_decode($json, true);
        if ($data === null) {
            $data = json_decode(Scanner::relaxJson($json), true);
        }
        return $data;
    }
}
