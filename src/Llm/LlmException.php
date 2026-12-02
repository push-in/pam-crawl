<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** An LLM call failed (network, HTTP status, or an unusable response). */
final class LlmException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $retryable = false)
    {
        parent::__construct($message, $status);
    }
}
