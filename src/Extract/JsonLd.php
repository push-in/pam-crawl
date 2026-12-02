<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Dot path into the page's JSON-LD nodes, optionally restricted by @type: #[JsonLd('offers.price', type: 'Product')] */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class JsonLd implements Source
{
    public function __construct(public string $path, public ?string $type = null)
    {
    }
}
