<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai IdentityChunking: the whole text as one chunk. */
final readonly class Identity implements Chunker
{
    public function chunk(string $text): array
    {
        return [$text];
    }
}
