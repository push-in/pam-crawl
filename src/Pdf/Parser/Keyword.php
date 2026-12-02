<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal Bare keyword / content-stream operator. */
final class Keyword
{
    /** @var array<string, self> */
    private static array $pool = [];

    private function __construct(public readonly string $word)
    {
    }

    public static function of(string $word): self
    {
        if (count(self::$pool) > 5_000) {
            self::$pool = [];
        }
        return self::$pool[$word] ??= new self($word);
    }
}
