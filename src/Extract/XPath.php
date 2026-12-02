<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class XPath implements Source
{
    public function __construct(public string $expression, public ?string $attr = null, public bool $all = false)
    {
    }
}
