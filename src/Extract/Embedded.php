<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Dot path into Tier-1 hydration data: #[Embedded('next.props.pageProps.product.title')]; `*` matches any key. */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Embedded implements Source
{
    public function __construct(public string $path)
    {
    }
}
