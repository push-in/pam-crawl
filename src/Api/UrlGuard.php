<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Crawler;

/**
 * SSRF protection for user-supplied URLs.
 *
 * check() rejects bad schemes and private/loopback/link-local/metadata hosts
 * up front; curlOptions() installs a CURLOPT_PREREQFUNCTION that re-checks the
 * actual connected IP on every transfer, which also covers redirects, links
 * followed by deep crawls and DNS rebinding.
 */
final readonly class UrlGuard
{
    private const array BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'];

    /**
     * @param list<string> $allowHosts when non-empty, only these hosts (and their subdomains) are accepted
     * @param list<string> $blockHosts hosts (and their subdomains) always rejected
     */
    public function __construct(
        public bool $allowPrivate = false,
        public array $allowHosts = [],
        public array $blockHosts = [],
        public bool $allowRaw = true,
        public int $maxLength = 4096,
    ) {
    }

    public static function fromEnv(): self
    {
        $list = static fn (string $name): array => array_values(array_filter(array_map(
            static fn (string $h): string => strtolower(trim($h)),
            explode(',', (string) getenv($name)),
        )));
        return new self(
            allowPrivate: Value::bool(getenv('CRAWL_ALLOW_PRIVATE') ?: false),
            allowHosts: $list('CRAWL_ALLOWED_HOSTS'),
            blockHosts: $list('CRAWL_BLOCKED_HOSTS'),
        );
    }

    /** Validates and normalizes a URL; throws \InvalidArgumentException with a client-safe message. */
    public function check(string $url, ?bool $allowRaw = null): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new \InvalidArgumentException('URL is empty.');
        }
        if (str_starts_with($url, 'raw:')) {
            if (!($allowRaw ?? $this->allowRaw)) {
                throw new \InvalidArgumentException('raw: URLs are not accepted here.');
            }
            return $url;
        }
        if (strlen($url) > $this->maxLength) {
            throw new \InvalidArgumentException('URL is too long.');
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) !== 1) {
            throw new \InvalidArgumentException("Invalid URL \"{$this->short($url)}\": must start with http:// or https://.");
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException("Invalid URL \"{$this->short($url)}\": only http and https are allowed.");
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new \InvalidArgumentException("Invalid URL \"{$this->short($url)}\": missing host.");
        }
        $this->checkHost($host);
        return $url;
    }

    public function checkHost(string $host): void
    {
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        foreach ($this->blockHosts as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                throw new \InvalidArgumentException("Host {$host} is blocked.");
            }
        }
        if ($this->allowHosts !== []) {
            $ok = false;
            foreach ($this->allowHosts as $allowed) {
                $ok = $ok || $host === $allowed || str_ends_with($host, '.' . $allowed);
            }
            if (!$ok) {
                throw new \InvalidArgumentException("Host {$host} is not in the allow list.");
            }
        }
        if ($this->allowPrivate) {
            return;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                throw new \InvalidArgumentException("Address {$host} is private or reserved (set CRAWL_ALLOW_PRIVATE=1 to allow).");
            }
            return;
        }
        if ($host === 'localhost' || !str_contains($host, '.')) {
            throw new \InvalidArgumentException("Host {$host} is local (set CRAWL_ALLOW_PRIVATE=1 to allow).");
        }
        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new \InvalidArgumentException("Host {$host} is local (set CRAWL_ALLOW_PRIVATE=1 to allow).");
            }
        }
        // Numeric shorthands ("2130706433", "0x7f.1", "127.1") resolve to loopback in libc.
        if (preg_match('/^[0-9.]+$|^0x[0-9a-f.]+$/i', $host) === 1) {
            throw new \InvalidArgumentException("Host {$host} is not a valid public hostname.");
        }
    }

    /** True for globally routable unicast addresses only. */
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            // IPv4-mapped / IPv4-compatible / NAT64 well-known prefix: judge the embedded IPv4.
            if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($bin, str_repeat("\0", 12))
                || str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
                $v4 = inet_ntop(substr($bin, 12));
                return $v4 !== false && self::isPublicIp($v4);
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !self::inCidr($ip, '100.64.0.0', 10);
    }

    /** Whether the guard refuses anything (private addresses, or hosts outside its lists). */
    public function restricts(): bool
    {
        return !$this->allowPrivate || $this->allowHosts !== [] || $this->blockHosts !== [];
    }

    /**
     * @return array<int, mixed> curl options enforcing the guard on the connected peer address
     * @throws \RuntimeException when curl cannot check the connected address (libcurl < 7.80)
     */
    public function curlOptions(): array
    {
        if ($this->allowPrivate) {
            return [];
        }
        if (!defined('CURLOPT_PREREQFUNCTION')) {
            // without it a public name that resolves to an internal address would pass
            throw new \RuntimeException('The URL guard needs libcurl 7.80 or newer (CURLOPT_PREREQFUNCTION) to check the connected address; set CRAWL_ALLOW_PRIVATE=1 to run without the guard.');
        }
        return [
            CURLOPT_PREREQFUNCTION => static fn (\CurlHandle $h, string $primaryIp, string $localIp, int $primaryPort, int $localPort): int
                => self::isPublicIp($primaryIp) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT,
        ];
    }

    /**
     * The crawler with the guard on every transfer, and on every request of a rendered page
     * (pushinbr/pam-crawl-browser fetches them through check(), with these curl options).
     */
    public function protect(Crawler $crawler): Crawler
    {
        if (!$this->restricts()) {
            return $crawler;
        }
        $options = $this->curlOptions();
        $crawler = $options === [] ? $crawler : $crawler->curlOptions($options);
        return $crawler->urlGuard(fn (string $url): string => $this->check($url, false));
    }

    private static function inCidr(string $ip, string $net, int $bits): bool
    {
        $a = ip2long($ip);
        $b = ip2long($net);
        if ($a === false || $b === false) {
            return false;
        }
        $mask = -1 << (32 - $bits);
        return ($a & $mask) === ($b & $mask);
    }

    private function short(string $url): string
    {
        return mb_strimwidth($url, 0, 120, '...');
    }
}
