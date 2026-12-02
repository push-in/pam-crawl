<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal Stream object: dictionary + raw (still encoded / encrypted) bytes. */
final class Stream
{
    public function __construct(public readonly Dict $dict, public string $raw, public readonly int $num = 0, public readonly int $gen = 0, public bool $decrypted = false)
    {
    }
}
