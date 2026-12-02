<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/**
 * robots.txt per RFC 9309: user-agent groups, longest-match Allow/Disallow,
 * `*` and `$` wildcards, Crawl-delay and Sitemap discovery.
 */
final class Robots
{
    private const float TTL = 86400.0;
    private const int MAX_HOSTS = 20_000;

    /** @var array<string, array{rules: list<array{bool, string}>, delay: ?float, sitemaps: list<string>, at: float}> */
    private array $hosts = [];
    private readonly string $token;

    public function __construct(string $userAgent)
    {
        $this->token = strtolower(preg_match('/^([A-Za-z0-9_-]+)/', $userAgent, $m) ? $m[1] : '*');
    }

    public function load(string $host, string $body, int $status): void
    {
        // 4xx => allow all; 5xx/unreachable => conservative "allow all" too (crawl4ai behaviour)
        /** @var array<string, array{rules: list<array{bool, string}>, delay: float|null}> $groups */
        $groups = [];
        $current = [];
        $lastWasAgent = false;
        $sitemaps = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);
            if ($key === 'user-agent') {
                if (!$lastWasAgent) {
                    $current = [];
                }
                $current[] = strtolower($value);
                $groups[strtolower($value)] ??= ['rules' => [], 'delay' => null];
                $lastWasAgent = true;
                continue;
            }
            $lastWasAgent = false;
            if ($key === 'sitemap') {
                $sitemaps[] = $value;
                continue;
            }
            foreach ($current as $agent) {
                $g = $groups[$agent] ?? ['rules' => [], 'delay' => null];
                if ($key === 'allow' || $key === 'disallow') {
                    if ($value === '' && $key === 'disallow') {
                        continue;
                    }
                    $g['rules'][] = [$key === 'allow', $value];
                } elseif ($key === 'crawl-delay' && is_numeric($value)) {
                    $g['delay'] = (float) $value;
                }
                $groups[$agent] = $g;
            }
        }
        $group = null;
        foreach ($groups as $agent => $rules) {
            if ($agent !== '*' && str_contains($this->token, $agent)) {
                $group = $rules;
                break;
            }
        }
        $group ??= $groups['*'] ?? ['rules' => [], 'delay' => null];
        if (count($this->hosts) >= self::MAX_HOSTS) {
            $this->hosts = array_slice($this->hosts, intdiv(self::MAX_HOSTS, 2), null, true);
        }
        $this->hosts[$host] = ['rules' => $group['rules'], 'delay' => $group['delay'], 'sitemaps' => $sitemaps, 'at' => microtime(true)];
    }

    public function known(string $host): bool
    {
        return isset($this->hosts[$host]) && microtime(true) - $this->hosts[$host]['at'] < self::TTL;
    }

    public function allowed(string $host, string $url): bool
    {
        $rules = $this->hosts[$host]['rules'] ?? [];
        if ($rules === []) {
            return true;
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query)) {
            $path .= '?' . $query;
        }
        $best = -1;
        $allow = true;
        foreach ($rules as [$isAllow, $pattern]) {
            if (self::matches($pattern, $path)) {
                $length = strlen($pattern);
                if ($length > $best || ($length === $best && $isAllow)) {
                    $best = $length;
                    $allow = $isAllow;
                }
            }
        }
        return $allow;
    }

    public function crawlDelay(string $host): ?float
    {
        return $this->hosts[$host]['delay'] ?? null;
    }

    /** @return list<string> */
    public function sitemaps(string $host): array
    {
        return $this->hosts[$host]['sitemaps'] ?? [];
    }

    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $regex = '#^' . str_replace('\*', '.*', preg_quote(rtrim($pattern, '$'), '#')) . ($anchored ? '$' : '') . '#';
        return (bool) preg_match($regex, $path);
    }
}
