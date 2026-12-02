<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Upper implements Transform
{
    public function apply(mixed $value, Context $ctx): mixed
    {
        return is_string($value) ? mb_strtoupper($value) : $value;
    }
}
