<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Class-level default item selector for extractAll(). */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Item
{
    public function __construct(public string $selector)
    {
    }
}
