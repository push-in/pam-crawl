<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Page-level facts: url, finalUrl, status, title. */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class PageValue implements Source
{
    public function __construct(public string $name)
    {
    }
}
