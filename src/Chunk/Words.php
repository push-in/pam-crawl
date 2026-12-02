<?php

declare(strict_types=1);

namespace Pam\Crawl\Chunk;

/** @internal Python str.split(): whitespace-separated words. */
final class Words
{
    /** @return list<string> */
    public static function of(string $text): array
    {
        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
