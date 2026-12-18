<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Fetch;

use Pam\Crawl\Fetch\CrossOrigin;
use PHPUnit\Framework\TestCase;

/** push-in/pam-team#888: what a redirect hop into another origin keeps of the curl options. */
final class CrossOriginTest extends TestCase
{
    public function testCredentialsForTheServerAreDropped(): void
    {
        $options = CrossOrigin::withoutCredentials([
            CURLOPT_URL => 'https://other.example/',
            CURLOPT_USERPWD => 'user:secret',
            CURLOPT_USERNAME => 'user',
            CURLOPT_PASSWORD => 'secret',
            CURLOPT_XOAUTH2_BEARER => 'token',
            CURLOPT_COOKIE => 'session=abc',
            CURLOPT_HTTPHEADER => ['Accept: text/html', 'Authorization: Bearer t', ' COOKIE : a=b', 'proxy-authorization: Basic x', 'X-Authorization-Hint: keep'],
            CURLOPT_PROXYUSERPWD => 'proxy:secret',
            CURLOPT_TIMEOUT_MS => 1000,
        ]);

        self::assertSame([
            CURLOPT_URL => 'https://other.example/',
            CURLOPT_HTTPHEADER => ['Accept: text/html', 'X-Authorization-Hint: keep'],
            CURLOPT_PROXYUSERPWD => 'proxy:secret',
            CURLOPT_TIMEOUT_MS => 1000,
        ], $options, 'the proxy keeps its own credentials, the server gets none');
    }

    public function testUnrestrictedAuthKeepsEverythingLikeCurl(): void
    {
        $options = [CURLOPT_USERPWD => 'user:secret', CURLOPT_HTTPHEADER => ['Authorization: Bearer t'], CURLOPT_UNRESTRICTED_AUTH => true];
        self::assertSame($options, CrossOrigin::withoutCredentials($options));
        $options[CURLOPT_UNRESTRICTED_AUTH] = 1;
        self::assertSame($options, CrossOrigin::withoutCredentials($options));
        $options[CURLOPT_UNRESTRICTED_AUTH] = false;
        self::assertSame([CURLOPT_HTTPHEADER => [], CURLOPT_UNRESTRICTED_AUTH => false], CrossOrigin::withoutCredentials($options));
    }
}
