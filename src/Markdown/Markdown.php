<?php

declare(strict_types=1);

namespace Pam\Crawl\Markdown;

/** crawl4ai MarkdownGenerationResult equivalent. Casts to the raw Markdown. */
final readonly class Markdown implements \Stringable
{
    public function __construct(
        public string $raw,
        public string $withCitations,
        public string $references,
    ) {
    }

    public function cited(): string
    {
        return rtrim($this->withCitations) . ($this->references !== '' ? "\n\n" . $this->references : "\n");
    }

    public function __toString(): string
    {
        return $this->raw;
    }
}
