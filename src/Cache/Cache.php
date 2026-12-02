<?php

declare(strict_types=1);

namespace Pam\Crawl\Cache;

use Pam\Crawl\Fetch\Response;

interface Cache
{
    public function get(string $url): ?CachedEntry;

    public function put(Response $response): void;

    /** Mark an entry fresh again after a 304 Not Modified. */
    public function touch(string $url): void;
}
