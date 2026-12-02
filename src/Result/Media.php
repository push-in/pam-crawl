<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

/** Image/video/audio reference with crawl4ai-style relevance score. */
final readonly class Media implements \JsonSerializable
{
    public function __construct(
        public string $src,
        public string $type = 'image',
        public string $alt = '',
        public string $description = '',
        public int $score = 0,
        public ?int $width = null,
        public ?int $height = null,
        public string $format = '',
        public int $groupId = 0,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
