<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/** One URL to fetch, plus crawl bookkeeping carried through to the result. */
final class Request
{
    public int $attempt = 0;
    public float $notBefore = 0.0;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly string $url,
        public readonly string $method = 'GET',
        public readonly ?string $body = null,
        public readonly array $headers = [],
        public readonly int $depth = 0,
        public readonly ?string $parent = null,
        public readonly float $score = 0.0,
        public readonly array $meta = [],
    ) {
    }

    public function host(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_HOST));
    }
}
