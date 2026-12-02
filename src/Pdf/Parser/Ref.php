<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal Indirect reference (num gen R). */
final class Ref
{
    public function __construct(public readonly int $num, public readonly int $gen = 0)
    {
    }
}
