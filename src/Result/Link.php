<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

final readonly class Link implements \JsonSerializable
{
    public function __construct(
        public string $url,
        public string $text,
        public string $title = '',
        public string $rel = '',
        public string $context = '',
        public bool $internal = true,
    ) {
    }

    public function nofollow(): bool
    {
        return str_contains($this->rel, 'nofollow');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['href' => $this->url, 'text' => $this->text, 'title' => $this->title, 'rel' => $this->rel, 'context' => $this->context];
    }
}
