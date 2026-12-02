<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Html\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase
{
    /** @return iterable<array{string, string, string}> RFC 3986 §5.4 examples */
    public static function resolutions(): iterable
    {
        $base = 'http://a/b/c/d;p?q';
        foreach ([
            'g' => 'http://a/b/c/g', './g' => 'http://a/b/c/g', 'g/' => 'http://a/b/c/g/', '/g' => 'http://a/g',
            '//g' => 'http://g', '?y' => 'http://a/b/c/d;p?y', 'g?y' => 'http://a/b/c/g?y', '#s' => 'http://a/b/c/d;p?q#s',
            '../g' => 'http://a/b/g', '../..' => 'http://a/', '../../g' => 'http://a/g', '.' => 'http://a/b/c/', '..' => 'http://a/b/',
        ] as $ref => $expected) {
            yield $ref => [$base, $ref, $expected];
        }
    }

    #[DataProvider('resolutions')]
    public function testResolve(string $base, string $ref, string $expected): void
    {
        self::assertSame($expected, Url::resolve($base, $ref));
    }

    public function testNormalizeDropsTrackingFragmentAndSortsQuery(): void
    {
        self::assertSame('https://ex.com/a?b=2&z=1', Url::normalize('HTTPS://Ex.com:443/a?z=1&utm_source=x&b=2&fbclid=9#top'));
    }

    public function testRegistrableDomain(): void
    {
        self::assertSame('example.co.uk', Url::domain('https://shop.example.co.uk/x'));
        self::assertSame('example.com.br', Url::domain('https://www.example.com.br/'));
        self::assertSame('github.com', Url::domain('https://docs.github.com/'));
    }
}
