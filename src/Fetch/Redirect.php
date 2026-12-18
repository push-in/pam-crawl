<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

use Pam\Crawl\Html\Url;

/**
 * @internal Redirect hops as curl builds them, for the engines that follow redirects
 * themselves so the URL guard checks every hop before it connects (Fetcher, HeadFetcher).
 */
final class Redirect
{
    public const array STATUS = [301, 302, 303, 307, 308];

    public static function is(int $status): bool
    {
        return in_array($status, self::STATUS, true);
    }

    /** Absolute http(s) URL of the next hop, or null for a location curl would not follow. */
    public static function target(string $from, string $location): ?string
    {
        $url = Url::resolve($from, trim($location));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (($scheme !== 'http' && $scheme !== 'https') || (string) parse_url($url, PHP_URL_HOST) === '') {
            return null;
        }
        return $url;
    }

    /** 303 (except after HEAD) and 301/302 after a POST turn into a GET without a body. */
    public static function becomesGet(int $status, string $method): bool
    {
        $method = strtoupper($method);
        return ($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST');
    }

    /** Whether the hop leaves the scheme, host or port: credentials must not follow it. */
    public static function crossesOrigin(string $from, string $to): bool
    {
        return strtolower((string) parse_url($to, PHP_URL_HOST)) !== strtolower((string) parse_url($from, PHP_URL_HOST))
            || strtolower((string) parse_url($to, PHP_URL_SCHEME)) !== strtolower((string) parse_url($from, PHP_URL_SCHEME))
            || (int) (parse_url($to, PHP_URL_PORT) ?? 0) !== (int) (parse_url($from, PHP_URL_PORT) ?? 0);
    }

    /**
     * Headers that carry credentials, dropped once a chain has crossed origins.
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function withoutCredentials(array $headers): array
    {
        return array_filter($headers, static fn (string $name): bool => !in_array(strtolower($name), ['authorization', 'cookie', 'proxy-authorization'], true), ARRAY_FILTER_USE_KEY);
    }
}
