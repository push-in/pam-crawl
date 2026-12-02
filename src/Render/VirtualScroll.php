<?php

declare(strict_types=1);

namespace Pam\Crawl\Render;

/** crawl4ai VirtualScrollConfig: collect items from virtualized lists that recycle DOM nodes. */
final readonly class VirtualScroll
{
    public function __construct(
        public string $container,
        public int $scrollCount = 10,
        /** 'container_height' | 'page_height' | pixels as numeric string */
        public string $scrollBy = 'container_height',
        public float $waitAfterScroll = 0.5,
    ) {
    }
}
