<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

final readonly class HttpResponse
{
    /** @param array<string, string> $headers lower-cased names */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
        public ?string $error = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->error === null && $this->status >= 200 && $this->status < 300;
    }

    /** 429, 408, 409, 5xx and network failures are worth retrying. */
    public function retryable(): bool
    {
        return $this->status === 0 || $this->status === 408 || $this->status === 409 || $this->status === 429 || $this->status >= 500;
    }

    /** Seconds from a Retry-After header, if present. */
    public function retryAfter(): ?float
    {
        $value = $this->headers['retry-after'] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }
        $time = strtotime($value);
        return $time === false ? null : max(0.0, (float) ($time - time()));
    }
}
