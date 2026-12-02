<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** crawl4ai ChunkingStrategy: splits text into chunks. */
interface Chunker
{
    /** @return list<string> */
    public function chunk(string $text): array;
}
