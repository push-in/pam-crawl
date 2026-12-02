<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Dom\Element;

/** URL resolution and normalization (RFC 3986), plus a few crawl-oriented helpers. */
final class Url
{
    private const array TRACKING = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'gclid', 'fbclid', 'msclkid', 'mc_cid', 'mc_eid', 'igshid', '_ga', '_gl', 'ref_src', 'yclid', 'dclid'];

    public const array SOCIAL = ['facebook.com', 'fb.com', 'twitter.com', 'x.com', 'instagram.com', 'linkedin.com',
        'pinterest.com', 'tiktok.com', 'youtube.com', 'youtu.be', 'reddit.com', 'snapchat.com', 'tumblr.com',
        'whatsapp.com', 'wa.me', 't.me', 'telegram.me', 'threads.net', 'bsky.app', 'mastodon.social', 'discord.gg',
        'discord.com', 'vk.com', 'weibo.com', 'medium.com', 'flickr.com', 'vimeo.com', 'twitch.tv'];

    /** @var array<string, array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false> small memo: link-heavy pages repeat bases */
    private static array $parsed = [];

    public static function resolve(string $base, string $href): string
    {
        $href = trim(str_replace(["\n", "\r", "\t"], '', $href));
        if ($href === '') {
            return $base;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return $href;
        }
        $b = self::$parsed[$base] ??= parse_url($base);
        if (count(self::$parsed) > 256) {
            self::$parsed = [$base => $b];
        }
        if (!is_array($b) || !isset($b['scheme'], $b['host'])) {
            return $href;
        }
        $scheme = $b['scheme'];
        $authority = $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (isset($b['user'])) {
            $authority = $b['user'] . (isset($b['pass']) ? ':' . $b['pass'] : '') . '@' . $authority;
        }
        if (str_starts_with($href, '//')) {
            return $scheme . ':' . $href;
        }
        $basePath = $b['path'] ?? '/';
        if ($href[0] === '#') {
            return $scheme . '://' . $authority . $basePath . (isset($b['query']) ? '?' . $b['query'] : '') . $href;
        }
        if ($href[0] === '?') {
            return $scheme . '://' . $authority . $basePath . $href;
        }
        $suffix = '';
        if (($cut = strcspn($href, '?#')) < strlen($href)) {
            $suffix = substr($href, $cut);
            $href = substr($href, 0, $cut);
        }
        $path = $href[0] === '/' ? $href : substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $href;
        return $scheme . '://' . $authority . self::removeDotSegments($path) . $suffix;
    }

    /** Canonical form for de-duplication: lower-case host, no fragment, no default port, no tracking params, sorted query. */
    public static function normalize(string $url, bool $stripQuery = false): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host'])) {
            return $url;
        }
        $scheme = strtolower($p['scheme'] ?? 'http');
        $host = strtolower($p['host']);
        $port = isset($p['port']) && !(($scheme === 'http' && $p['port'] === 80) || ($scheme === 'https' && $p['port'] === 443)) ? ':' . $p['port'] : '';
        $path = self::removeDotSegments($p['path'] ?? '/');
        $path = preg_replace_callback('/%[0-9a-f]{2}/i', static fn ($m) => strtoupper($m[0]), $path) ?? $path;
        $query = '';
        if (!$stripQuery && isset($p['query']) && $p['query'] !== '') {
            $pairs = array_filter(explode('&', $p['query']), static function (string $pair): bool {
                $key = strtolower(urldecode(explode('=', $pair, 2)[0]));
                return $pair !== '' && !in_array($key, self::TRACKING, true) && !str_starts_with($key, 'utm_');
            });
            sort($pairs);
            $query = $pairs !== [] ? '?' . implode('&', $pairs) : '';
        }
        return $scheme . '://' . $host . $port . $path . $query;
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /** Approximate registrable domain (eTLD+1) without a PSL download: handles common 2-level public suffixes. */
    public static function domain(string $url): string
    {
        $host = preg_replace('/^www\d?\./', '', self::host($url)) ?? '';
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        $labels = explode('.', $host);
        $n = count($labels);
        if ($n <= 2) {
            return $host;
        }
        $sld = $labels[$n - 2];
        $twoLevel = in_array($sld, ['com', 'net', 'org', 'gov', 'edu', 'co', 'ac', 'or', 'ne', 'go', 'gob', 'mil', 'nom', 'ltd', 'plc', 'sch'], true)
            && strlen($labels[$n - 1]) === 2;
        return implode('.', array_slice($labels, $twoLevel ? -3 : -2));
    }

    public static function isSocial(string $url): bool
    {
        $host = self::host($url);
        foreach (self::SOCIAL as $social) {
            if ($host === $social || str_ends_with($host, '.' . $social)) {
                return true;
            }
        }
        return false;
    }

    /** Best image URL: src, lazy-load attributes, or the largest srcset candidate. */
    public static function imageSource(Element $img): ?string
    {
        foreach (['data-src', 'data-lazy-src', 'data-original', 'data-url', 'data-hi-res-src', 'src'] as $attr) {
            $value = trim((string) $img->getAttribute($attr));
            if ($value !== '' && !str_starts_with($value, 'data:image/gif') && !str_starts_with($value, 'data:image/svg')) {
                return $value;
            }
        }
        $srcset = $img->getAttribute('srcset') ?? $img->getAttribute('data-srcset');
        if ($srcset !== null && $srcset !== '') {
            $best = null;
            $bestWidth = -1.0;
            foreach (explode(',', $srcset) as $candidate) {
                $parts = preg_split('/\s+/', trim($candidate)) ?: [];
                if (($parts[0] ?? '') === '') {
                    continue;
                }
                $w = (float) ($parts[1] ?? '1');
                if ($w > $bestWidth) {
                    $bestWidth = $w;
                    $best = $parts[0];
                }
            }
            return $best;
        }
        return null;
    }

    private static function removeDotSegments(string $path): string
    {
        if (!str_contains($path, '.')) {
            return $path === '' ? '/' : $path;
        }
        $out = [];
        foreach (explode('/', $path) as $i => $segment) {
            if ($segment === '..') {
                if (count($out) > 1) {
                    array_pop($out);
                }
            } elseif ($segment !== '.') {
                $out[] = $segment;
            }
        }
        $result = implode('/', $out);
        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $result .= '/';
        }
        return $result === '' ? '/' : ($result[0] === '/' ? $result : '/' . $result);
    }
}
