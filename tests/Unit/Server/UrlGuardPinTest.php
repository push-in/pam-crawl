<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Server;

use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Crawl;
use PHPUnit\Framework\TestCase;

/** UrlGuard::pin(): resolve, check every address, pin the transfer (push-in/pam-team#251). */
final class UrlGuardPinTest extends TestCase
{
    private const string PUBLIC_V4 = '93.184.215.14';
    private const string PUBLIC_V6 = '2606:2800:21f:cb07:6820:80da:af6b:8b2c';

    public function testPinsTheCheckedAddressForTheUrlsHostAndPort(): void
    {
        $guard = self::guard(['shop.example' => [self::PUBLIC_V6, self::PUBLIC_V4]]);
        $entries = $guard->pin('https://Shop.Example/a?b=1')[CURLOPT_RESOLVE];
        $prefix = self::prefix();
        // IPv4 first, for the name with and without the trailing dot
        self::assertSame([$prefix . 'shop.example:443:' . self::PUBLIC_V4, $prefix . 'shop.example.:443:' . self::PUBLIC_V4], $entries);
        self::assertSame([$prefix . 'shop.example:8080:' . self::PUBLIC_V4, $prefix . 'shop.example.:8080:' . self::PUBLIC_V4], $guard->pin('http://shop.example.:8080/')[CURLOPT_RESOLVE]);
        self::assertSame([$prefix . 'v6.example:80:[' . self::PUBLIC_V6 . ']', $prefix . 'v6.example.:80:[' . self::PUBLIC_V6 . ']'], self::guard(['v6.example' => [self::PUBLIC_V6]])->pin('http://v6.example/')[CURLOPT_RESOLVE]);
    }

    public function testRefusesANameWithAnyAddressThatIsNotPublic(): void
    {
        foreach ([
            'loopback.example' => ['127.0.0.1'],
            'metadata.example' => ['169.254.169.254'],
            'mixed.example' => [self::PUBLIC_V4, '::1'], // public A, internal AAAA
            'mapped.example' => [self::PUBLIC_V4, '::ffff:10.0.0.1'],
            'ula.example' => [self::PUBLIC_V6, 'fd00::1'],
        ] as $host => $addresses) {
            try {
                self::guard([$host => $addresses])->pin('https://' . $host . '/');
                self::fail($host . ' was pinned');
            } catch (\InvalidArgumentException $e) {
                self::assertSame("Host {$host} resolves to a private or reserved address (set CRAWL_ALLOW_PRIVATE=1 to allow).", $e->getMessage());
            }
        }
        $this->expectExceptionMessage('Host nowhere.example does not resolve.');
        self::guard([])->pin('https://nowhere.example/');
    }

    public function testDnsRebindingCannotSwapTheAddressAfterTheCheck(): void
    {
        // first answer public (TTL 0), every later one internal: the transfer gets the first,
        // checked, address in CURLOPT_RESOLVE and never asks DNS itself
        $calls = 0;
        $guard = new UrlGuard(resolver: static function (string $host) use (&$calls): array {
            return ++$calls === 1 ? [self::PUBLIC_V4] : ['127.0.0.1'];
        });
        $pin = $guard->pin('http://rebind.example/');
        self::assertSame(1, $calls);
        self::assertStringEndsWith(':80:' . self::PUBLIC_V4, $pin[CURLOPT_RESOLVE][0]);
        $this->expectException(\InvalidArgumentException::class);
        $guard->pin('http://rebind.example/'); // the next transfer resolves again and is refused
    }

    public function testNothingToPin(): void
    {
        $never = new UrlGuard(resolver: static fn (string $host): array => throw new \LogicException('resolved ' . $host));
        self::assertSame([], $never->pin('https://93.184.215.14/'), 'an IP literal is judged by check()');
        self::assertSame([], $never->pin('http://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]:8080/'));
        self::assertSame([], (new UrlGuard(allowPrivate: true, resolver: $never->resolver))->pin('http://intranet.local/'));
        $this->expectException(\InvalidArgumentException::class);
        $never->pin('http://10.0.0.1/'); // check() first: no DNS for a refused URL
    }

    public function testProtectPinsUnlessAProxyResolvesTheDestination(): void
    {
        $guard = self::guard(['example.com' => [self::PUBLIC_V4]]);
        $pinning = $guard->protect(Crawl::url('https://example.com/'))->options()->urlGuard;
        self::assertInstanceOf(\Closure::class, $pinning);
        self::assertArrayHasKey(CURLOPT_RESOLVE, $pinning('https://example.com/a.png'));

        $proxied = $guard->protect(Crawl::url('https://example.com/')->proxy('http://proxy.example:3128'))->options()->urlGuard;
        self::assertInstanceOf(\Closure::class, $proxied);
        self::assertSame('https://unresolvable.example/', $proxied('https://unresolvable.example/'));
    }

    public function testSystemResolverFollowsTheHostsFile(): void
    {
        self::assertContains('127.0.0.1', UrlGuard::resolve('localhost'));
        self::assertSame([], UrlGuard::resolve('does-not-exist.invalid'));
    }

    /** @param array<string, list<string>> $records */
    private static function guard(array $records): UrlGuard
    {
        return new UrlGuard(resolver: static fn (string $host): array => $records[$host] ?? []);
    }

    private static function prefix(): string
    {
        return (curl_version()['version_number'] ?? 0) >= 0x074B00 ? '+' : '';
    }
}
