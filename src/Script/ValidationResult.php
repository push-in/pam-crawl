<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

final readonly class ValidationResult
{
    /**
     * @param list<ErrorDetail> $errors
     * @param list<WarningDetail> $warnings
     */
    public function __construct(public bool $valid, public array $errors = [], public array $warnings = [])
    {
    }

    public function firstError(): ?ErrorDetail
    {
        return $this->errors[0] ?? null;
    }

    /** @return array{valid: bool, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'valid' => $this->valid,
            'errors' => array_map(static fn (ErrorDetail $e): array => $e->toArray(), $this->errors),
            'warnings' => array_map(static fn (WarningDetail $w): array => $w->toArray(), $this->warnings),
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
