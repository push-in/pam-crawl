<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Trim implements Transform
{
    public function __construct(public string $characters = " \t\n\r\0\x0B")
    {
    }

    public function apply(mixed $value, Context $ctx): mixed
    {
        return is_string($value) ? trim($value, $this->characters) : $value;
    }
}
