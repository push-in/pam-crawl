<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** Token accounting (crawl4ai TokenUsage). Immutable; combine with plus(). */
final readonly class TokenUsage implements \JsonSerializable
{
    /**
     * @param array<string, int> $promptDetails e.g. cached_tokens
     * @param array<string, int> $completionDetails e.g. reasoning_tokens
     */
    public function __construct(
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
        public int $requests = 0,
        public array $promptDetails = [],
        public array $completionDetails = [],
    ) {
    }

    public function plus(self $other): self
    {
        $sum = static function (array $a, array $b): array {
            foreach ($b as $k => $v) {
                $a[$k] = ($a[$k] ?? 0) + $v;
            }
            return $a;
        };
        return new self(
            $this->promptTokens + $other->promptTokens,
            $this->completionTokens + $other->completionTokens,
            $this->totalTokens + $other->totalTokens,
            $this->requests + $other->requests,
            $sum($this->promptDetails, $other->promptDetails),
            $sum($this->completionDetails, $other->completionDetails),
        );
    }

    /** @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, requests: int, prompt_tokens_details: array<string, int>, completion_tokens_details: array<string, int>} */
    public function jsonSerialize(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'total_tokens' => $this->totalTokens,
            'requests' => $this->requests,
            'prompt_tokens_details' => $this->promptDetails,
            'completion_tokens_details' => $this->completionDetails,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            Value::int($data['prompt_tokens'] ?? 0),
            Value::int($data['completion_tokens'] ?? 0),
            Value::int($data['total_tokens'] ?? 0),
            Value::int($data['requests'] ?? 0),
            self::ints($data['prompt_tokens_details'] ?? []),
            self::ints($data['completion_tokens_details'] ?? []),
        );
    }

    /** @return array<string, int> */
    private static function ints(mixed $values): array
    {
        $out = [];
        foreach (Value::map($values) as $k => $v) {
            $out[$k] = Value::int($v);
        }
        return $out;
    }
}
