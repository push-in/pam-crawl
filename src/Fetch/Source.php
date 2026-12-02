<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/**
 * Supplies requests to the Fetcher. A deep crawl adds to its source while the
 * fetcher is running, so `next()` returning null only means "nothing right now".
 */
interface Source
{
    public function next(): ?Request;
}
