<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Seed\Data;

/** One page in the adaptive knowledge base (its Markdown plus light metadata). */
final readonly class Document implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $metadata
     * @param list<string> $links internal link URLs found on the page
     */
    public function __construct(
        public string $url,
        public string $content,
        public array $metadata = [],
        public array $links = [],
        public ?string $timestamp = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $links = $data['links'] ?? [];
        if (is_array($links) && isset($links['internal']) && is_array($links['internal'])) {
            $links = array_map(static fn (mixed $l): string => is_array($l) ? Data::str($l['href'] ?? '') : Data::str($l), $links['internal']);
        }
        return new self(
            Data::str($data['url'] ?? ''),
            Data::str($data['content'] ?? ''),
            is_array($data['metadata'] ?? null) ? Data::map($data['metadata']) : [],
            is_array($links) ? array_values(array_filter(Data::strings($links))) : [],
            isset($data['timestamp']) ? Data::str($data['timestamp']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['url' => $this->url, 'timestamp' => $this->timestamp, 'content' => $this->content, 'metadata' => $this->metadata,
            'links' => ['internal' => $this->links]];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
