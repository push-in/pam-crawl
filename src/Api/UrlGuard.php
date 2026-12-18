<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Crawler;

/**
 * SSRF protection for user-supplied URLs.
 *
 * check() rejects bad schemes and private/loopback/link-local/metadata hosts
 * up front. pin() also resolves the host, refuses it when any of its addresses
 * is not public and returns the curl options that make the transfer connect to
 * that checked address only (CURLOPT_RESOLVE), so a name that points inside
 * never gets a TCP connection, not even one closed before the first byte, and
 * a DNS answer that changes after the check (rebinding) is never used.
 * curlOptions() installs a CURLOPT_PREREQFUNCTION that re-checks the actual
 * connected IP on every transfer, as a second layer (and the only one through
 * a proxy, where the guard sees the proxy's address, not the destination's).
 */
final readonly class UrlGuard
{
    private const array BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'];

    /**
     * @param list<string> $allowHosts when non-empty, only these hosts (and their subdomains) are accepted
     * @param list<string> $blockHosts hosts (and their subdomains) always rejected
     * @param (\Closure(string): list<string>)|null $resolver the A and AAAA addresses of a host
     *        (an empty list when it does not resolve); defaults to resolve()
     */
    public function __construct(
        public bool $allowPrivate = false,
        public array $allowHosts = [],
        public array $blockHosts = [],
        public bool $allowRaw = true,
        public int $maxLength = 4096,
        public ?\Closure $resolver = null,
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

    /**
     * check() for a URL about to be fetched, plus the curl options that pin the transfer to the
     * address that was checked: CURLOPT_RESOLVE for the URL's host and port, so curl neither
     * resolves the name again nor connects anywhere else, while SNI, the Host header and the
     * certificate check keep the name. Every address of the host must be public: a name with a
     * public A and an internal AAAA is refused. Empty when there is nothing to pin (private
     * addresses allowed, or an IP literal, which check() already judged).
     *
     * @return array<int, mixed>
     * @throws \InvalidArgumentException with a client-safe message
     */
    public function pin(string $url): array
    {
        $url = $this->check($url, false);
        if ($this->allowPrivate) {
            return [];
        }
        $parts = (array) parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $bare = rtrim(trim($host, '[]'), '.');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return [];
        }
        $ascii = self::ascii($bare);
        $addresses = ($this->resolver ?? self::resolve(...))($ascii);
        if ($addresses === []) {
            throw new \InvalidArgumentException("Host {$bare} does not resolve.");
        }
        $chosen = null;
        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                throw new \InvalidArgumentException("Host {$bare} resolves to a private or reserved address (set CRAWL_ALLOW_PRIVATE=1 to allow).");
            }
            if ($chosen === null || (str_contains($chosen, ':') && !str_contains($address, ':'))) {
                $chosen = $address; // the first IPv4, else the first IPv6
            }
        }
        $port = (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80));
        $target = str_contains((string) $chosen, ':') ? '[' . $chosen . ']' : (string) $chosen;
        // '+' (libcurl 7.75+) lets the entry expire from a long-lived multi handle's DNS cache
        $prefix = (curl_version()['version_number'] ?? 0) >= 0x074B00 ? '+' : '';
        $entries = [];
        foreach (array_unique([$bare, $bare . '.', $ascii, $ascii . '.']) as $name) {
            $entries[] = $prefix . $name . ':' . $port . ':' . $target;
        }
        return [CURLOPT_RESOLVE => $entries];
    }

    /**
     * The A and AAAA addresses of $host from the system resolver: A through gethostbynamel(),
     * which follows nsswitch (/etc/hosts included, like curl), and AAAA from DNS. Successful
     * answers are kept for 10 seconds per process, so a deep crawl does not block on DNS for
     * every page of the same host.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        /** @var array<string, array{float, list<string>}> $cache */
        static $cache = [];
        $now = microtime(true);
        if (isset($cache[$host]) && $cache[$host][0] > $now) {
            return $cache[$host][1];
        }
        $addresses = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }
        $addresses = array_values(array_unique($addresses));
        if ($addresses !== []) {
            if (count($cache) >= 256) {
                $cache = array_filter($cache, static fn (array $entry): bool => $entry[0] > $now);
                if (count($cache) >= 256) {
                    $cache = [];
                }
            }
            $cache[$host] = [$now + 10.0, $addresses];
        }
        return $addresses;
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
     * The crawler with the guard on every transfer: each URL, redirect hops included, goes
     * through pin() and the transfer connects to the checked address only. Every request of a
     * rendered page goes the same way (pushinbr/pam-crawl-browser fetches them through the
     * guard, with these curl options). Call it after ->proxy(): through a proxy the destination
     * is resolved by the proxy, so the guard only checks the URL and the proxy's address.
     */
    public function protect(Crawler $crawler): Crawler
    {
        if (!$this->restricts()) {
            return $crawler;
        }
        $options = $this->curlOptions();
        $crawler = $options === [] ? $crawler : $crawler->curlOptions($options);
        if ($this->allowPrivate || $crawler->options()->proxies !== []) {
            return $crawler->urlGuard(fn (string $url): string => $this->check($url, false));
        }
        return $crawler->urlGuard(fn (string $url): array => $this->pin($url));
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

    private static function ascii(string $host): string
    {
        if (preg_match('/[^\x00-\x7f]/', $host) !== 1 || !function_exists('idn_to_ascii')) {
            return $host;
        }
        $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        return is_string($ascii) && $ascii !== '' ? strtolower($ascii) : $host;
    }

    private function short(string $url): string
    {
        return mb_strimwidth($url, 0, 120, '...');
    }
}
