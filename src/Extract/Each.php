<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Nested list of objects: #[Css('.variant', all: true), Each(Variant::class)] */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Each
{
    /** @param class-string $class */
    public function __construct(public string $class)
    {
    }
}
