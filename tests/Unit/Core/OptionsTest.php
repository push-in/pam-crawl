<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Options;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase
{
    /** Constructor order of the v0.1.4 release: new parameters are appended, so positional callers keep working. */
    private const RELEASED_ORDER = [
        'concurrency', 'perHost', 'delay', 'timeout', 'connectTimeout', 'retries', 'maxBytes', 'maxRedirects',
        'userAgent', 'headers', 'cookies', 'proxies', 'verifyTls', 'respectRobots', 'acceptTypes', 'method', 'body',
        'allowFiles', 'downloadsPath', 'maxDownloadBytes', 'certificate', 'userAgents', 'jitter', 'cookieJar',
        'curlOptions', 'cachePath', 'cacheMode', 'cacheTtl', 'selector', 'target', 'excludeTags', 'excludeSelector',
        'wordThreshold', 'excludeExternalLinks', 'excludeSocialLinks', 'excludeDomains', 'excludeExternalImages',
        'removeForms', 'excludeInternalLinks', 'excludeAllImages', 'onlyText', 'keepAttributes', 'keepDataAttributes',
        'citations', 'includeImages', 'includeLinks', 'filter', 'renderMode', 'render',
    ];

    public function testReleasedConstructorOrderIsKept(): void
    {
        $names = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(Options::class, '__construct'))->getParameters(),
        );

        self::assertSame(self::RELEASED_ORDER, array_slice($names, 0, count(self::RELEASED_ORDER)));
    }

    public function testPositionalArgumentsAfterCurlOptionsKeepTheirMeaning(): void
    {
        $defaults = new Options();
        $options = new Options(
            $defaults->concurrency, $defaults->perHost, $defaults->delay, $defaults->timeout,
            $defaults->connectTimeout, $defaults->retries, $defaults->maxBytes, $defaults->maxRedirects,
            $defaults->userAgent, [], [], [], true, false, $defaults->acceptTypes, 'GET', null, false, null,
            $defaults->maxDownloadBytes, false, [], 0.0, null, [],
            '/tmp/pam-crawl-cache', CacheMode::Bypass,
        );

        self::assertSame('/tmp/pam-crawl-cache', $options->cachePath);
        self::assertSame(CacheMode::Bypass, $options->cacheMode);
        self::assertNull($options->urlGuard);
    }
}
