<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

/** A discovered link being considered for crawling. */
final readonly class Candidate
{
    public function __construct(
        public string $url,
        public int $depth,
        public ?string $parent = null,
        public string $anchor = '',
        public string $context = '',
    ) {
    }
}
