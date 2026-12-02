<?php

declare(strict_types=1);

namespace Pam\Crawl\Hub;

/** Registers a Hub\Crawler under a name, with crawl4ai-style __meta__ information. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsCrawler
{
    /** @param array<string, mixed> $meta extra metadata (e.g. input/output schema, tags) */
    public function __construct(
        public string $name,
        public string $description = '',
        public string $version = '1.0.0',
        public array $meta = [],
    ) {
    }
}
