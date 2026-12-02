<?php

declare(strict_types=1);

namespace Pam\Crawl\Cache;

/** Mirrors crawl4ai's CacheMode. */
enum CacheMode: int
{
    case Enabled = 1;   // read fresh entries, revalidate stale ones (ETag/Last-Modified), write
    case Disabled = 2;  // no cache at all
    case ReadOnly = 3;  // never touch the network
    case WriteOnly = 4; // always fetch, store the result
    case Bypass = 5;    // fetch fresh this time, keep the store unchanged

    public function reads(): bool
    {
        return $this === self::Enabled || $this === self::ReadOnly;
    }

    public function writes(): bool
    {
        return $this === self::Enabled || $this === self::WriteOnly;
    }
}
