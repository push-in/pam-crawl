<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** CSS selector (or XPath when it starts with / or ./). Text by default; `attr`, `html` or `all` matches. */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Css implements Source
{
    public function __construct(
        public string $selector,
        public ?string $attr = null,
        public bool $html = false,
        public bool $all = false,
    ) {
    }
}
