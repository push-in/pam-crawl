<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

/** Resource ceilings for untrusted callers (server, MCP). The CLI uses `unbounded()`. */
final readonly class Limits
{
    public function __construct(
        public int $maxUrls = 100,
        public int $maxPages = 100,
        public int $maxDepth = 5,
        public int $maxConcurrency = 64,
        public float $deadline = 120.0,
        public int $maxBodyBytes = 1024 * 1024,
        public int $maxOutputChars = 200_000,
    ) {
    }

    public static function fromEnv(): self
    {
        $int = static fn (string $name, int $default): int => is_numeric(getenv($name)) ? max(1, (int) getenv($name)) : $default;
        return new self(
            maxUrls: $int('CRAWL_MAX_URLS', 100),
            maxPages: $int('CRAWL_MAX_PAGES', 100),
            maxDepth: $int('CRAWL_MAX_DEPTH', 5),
            maxConcurrency: $int('CRAWL_MAX_CONCURRENCY', 64),
            deadline: (float) $int('CRAWL_DEADLINE', 120),
            maxBodyBytes: $int('CRAWL_MAX_BODY', 1024 * 1024),
            maxOutputChars: $int('CRAWL_MAX_OUTPUT_CHARS', 200_000),
        );
    }

    public static function unbounded(): self
    {
        return new self(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, INF, PHP_INT_MAX, PHP_INT_MAX);
    }
}
