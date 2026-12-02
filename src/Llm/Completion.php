<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** One LLM response. */
final readonly class Completion implements \Stringable
{
    /** @param array<string, mixed> $raw decoded provider response */
    public function __construct(
        public string $text,
        public TokenUsage $usage,
        public string $model = '',
        public ?string $finishReason = null,
        public array $raw = [],
    ) {
    }

    /** Decoded JSON body of the text (code fences tolerated), or null. */
    public function json(): mixed
    {
        return Json::decode($this->text);
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
