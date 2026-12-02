<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** @internal */
final readonly class Token
{
    public function __construct(
        public string $type,
        public string $value,
        public int $offset,
        public int $end,
        public int $line,
        public int $column,
    ) {
    }
}
