<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Text\SimHash;
use PHPUnit\Framework\TestCase;

final class SimHashTest extends TestCase
{
    public function testDistanceCountsDifferingBits(): void
    {
        self::assertSame(0, SimHash::distance(0b1011, 0b1011));
        self::assertSame(2, SimHash::distance(0b1011, 0b1110));
    }

    public function testDistanceTerminatesWhenTheSignBitDiffers(): void
    {
        self::assertSame(1, SimHash::distance(PHP_INT_MIN, 0));
        self::assertSame(64, SimHash::distance(-1, 0));
        self::assertSame(2, SimHash::distance(PHP_INT_MIN | 1, 0));
    }

    public function testNearDuplicateTextsAreClose(): void
    {
        $text = str_repeat('the quick brown fox jumps over the lazy dog while the cat sleeps ', 20);
        self::assertSame(0, SimHash::distance(SimHash::of($text), SimHash::of($text)));
        self::assertLessThanOrEqual(3, SimHash::distance(SimHash::of($text), SimHash::of($text . ' extra')));
    }
}
