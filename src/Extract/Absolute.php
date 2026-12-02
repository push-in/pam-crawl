<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Resolve a relative URL against the page. Applied automatically for href/src attributes. */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Absolute implements Transform
{
    public function apply(mixed $value, Context $ctx): mixed
    {
        return is_string($value) && $value !== '' ? \Pam\Crawl\Html\Url::resolve($ctx->baseUrl, $value) : $value;
    }
}
