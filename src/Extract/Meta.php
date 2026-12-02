<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Meta tag by name/property (og:title, description...) or a Meta field (title, canonical, lang). */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Meta implements Source
{
    public function __construct(public string $name)
    {
    }
}
