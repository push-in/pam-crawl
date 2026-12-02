<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** An LLM answer grounded in numbered page passages. */
final readonly class Answer implements \Stringable, \JsonSerializable
{
    /**
     * @param list<array{n: int, text: string}> $citations passages the answer cites, by number
     * @param list<string> $context all passages sent, numbered from 1
     */
    public function __construct(
        public string $text,
        public array $citations,
        public array $context,
        public TokenUsage $usage,
        public string $url = '',
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }

    /** @return array{answer: string, citations: list<array{n: int, text: string}>, url: string, usage: TokenUsage} */
    public function jsonSerialize(): array
    {
        return ['answer' => $this->text, 'citations' => $this->citations, 'url' => $this->url, 'usage' => $this->usage];
    }
}
