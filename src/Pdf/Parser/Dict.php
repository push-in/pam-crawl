<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal PDF dictionary; values are raw (may be Ref). */
final class Dict
{
    /** @param array<string, mixed> $items */
    public function __construct(public array $items = [])
    {
    }

    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }

    /** Name value of a key (no resolution of references). */
    public function name(string $key): ?string
    {
        $v = $this->items[$key] ?? null;
        return $v instanceof Name ? $v->name : null;
    }
}
