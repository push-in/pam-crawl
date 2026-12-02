<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal PDF name object (/Foo), without the slash. */
final class Name
{
    /** @var array<string, self> */
    private static array $pool = [];

    private function __construct(public readonly string $name)
    {
    }

    public static function of(string $name): self
    {
        if (count(self::$pool) > 20_000) {
            self::$pool = [];
        }
        return self::$pool[$name] ??= new self($name);
    }
}
