<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/**
 * Realistic user agents and the matching browser header set, including Chrome
 * client hints (sec-ch-ua*), so plain HTTP requests look like the browser the UA
 * claims to be (crawl4ai user_agent_mode="random" + generate_client_hints).
 */
final class UserAgent
{
    private const array CHROME_VERSIONS = ['142.0.0.0', '141.0.0.0', '140.0.0.0'];
    private const array FIREFOX_VERSIONS = ['145.0', '144.0'];
    private const array PLATFORMS = [
        'windows' => 'Windows NT 10.0; Win64; x64',
        'macos' => 'Macintosh; Intel Mac OS X 10_15_7',
        'linux' => 'X11; Linux x86_64',
        'android' => 'Linux; Android 14; K',
        'ios' => 'iPhone; CPU iPhone OS 18_6 like Mac OS X',
    ];

    /**
     * @param 'desktop'|'mobile'|null $device
     * @param 'windows'|'macos'|'linux'|'android'|'ios'|null $os
     * @param 'chrome'|'edge'|'firefox'|'safari'|null $browser
     */
    public static function random(?string $device = null, ?string $os = null, ?string $browser = null): string
    {
        $device ??= mt_rand(0, 4) === 0 ? 'mobile' : 'desktop';
        $os ??= $device === 'mobile' ? (mt_rand(0, 1) ? 'android' : 'ios') : ['windows', 'windows', 'macos', 'linux'][mt_rand(0, 3)];
        $browser ??= match ($os) {
            'ios' => 'safari',
            'macos' => ['chrome', 'safari', 'firefox'][mt_rand(0, 2)],
            default => ['chrome', 'chrome', 'edge', 'firefox'][mt_rand(0, 3)],
        };
        $platform = self::PLATFORMS[$os];
        $chrome = self::CHROME_VERSIONS[mt_rand(0, count(self::CHROME_VERSIONS) - 1)];
        $mobile = $device === 'mobile' ? ' Mobile' : '';
        return match ($browser) {
            'firefox' => 'Mozilla/5.0 (' . ($os === 'android' ? 'Android 14; Mobile' : $platform) . '; rv:' . self::FIREFOX_VERSIONS[0] . ') Gecko/20100101 Firefox/' . self::FIREFOX_VERSIONS[mt_rand(0, 1)],
            'safari' => 'Mozilla/5.0 (' . $platform . ') AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6' . ($os === 'ios' ? ' Mobile/15E148' : '') . ' Safari/604.1',
            'edge' => "Mozilla/5.0 ({$platform}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$chrome}{$mobile} Safari/537.36 Edg/" . $chrome,
            default => "Mozilla/5.0 ({$platform}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$chrome}{$mobile} Safari/537.36",
        };
    }

    /**
     * @param 'desktop'|'mobile'|null $device
     * @return list<string> a pool for per-request rotation
     */
    public static function pool(int $size = 12, ?string $device = null): array
    {
        $pool = [];
        for ($i = 0; $i < $size; ++$i) {
            $pool[] = self::random($device);
        }
        return array_values(array_unique($pool));
    }

    /** @return array<string, string> lower-case header => value, consistent with the UA */
    public static function headers(string $userAgent): array
    {
        $headers = [
            'accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'accept-language' => 'en-US,en;q=0.9,pt-BR;q=0.8,pt;q=0.7',
            'upgrade-insecure-requests' => '1',
            'sec-fetch-dest' => 'document',
            'sec-fetch-mode' => 'navigate',
            'sec-fetch-site' => 'none',
            'sec-fetch-user' => '?1',
        ];
        $hints = self::clientHints($userAgent);
        return $hints + $headers;
    }

    /** @return array<string, string> sec-ch-ua headers for Chromium-based UAs (empty otherwise) */
    public static function clientHints(string $userAgent): array
    {
        if (!preg_match('#Chrome/(\d+)#', $userAgent, $m) || str_contains($userAgent, 'Firefox/')) {
            return [];
        }
        $major = $m[1];
        $brand = str_contains($userAgent, 'Edg/') ? '"Microsoft Edge";v="' . $major . '"' : '"Google Chrome";v="' . $major . '"';
        $platform = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'macOS',
            str_contains($userAgent, 'CrOS') => 'Chrome OS',
            default => 'Linux',
        };
        return [
            'sec-ch-ua' => '"Chromium";v="' . $major . '", ' . $brand . ', "Not_A Brand";v="99"',
            'sec-ch-ua-mobile' => str_contains($userAgent, 'Mobile') ? '?1' : '?0',
            'sec-ch-ua-platform' => '"' . $platform . '"',
        ];
    }
}
