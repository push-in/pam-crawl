<?php

declare(strict_types=1);

namespace Pam\Crawl\Discover;

/** A JSON endpoint behind a page, found without running its JavaScript. */
final readonly class ApiEndpoint implements \JsonSerializable
{
    public function __construct(
        public string $url,
        /** next-data | nuxt-payload | gatsby-page-data | wp-json | shopify | graphql | bundle | inline */
        public string $source,
        public string $method = 'GET',
        public int $status = 0,
        public mixed $data = null,
        public int $bytes = 0,
        public bool $verified = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['url' => $this->url, 'source' => $this->source, 'method' => $this->method, 'status' => $this->status,
            'bytes' => $this->bytes, 'verified' => $this->verified];
    }
}
