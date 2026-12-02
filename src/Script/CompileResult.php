<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** Result of compiling C4A-Script (crawl4ai CompilationResult): never throws. */
final readonly class CompileResult
{
    /**
     * @param list<string>|null $jsCode one JavaScript snippet per statement (null on failure)
     * @param list<ErrorDetail> $errors
     * @param list<WarningDetail> $warnings
     * @param array<string, int> $metadata lineCount, statementCount
     */
    public function __construct(
        public bool $success,
        public ?array $jsCode = null,
        public array $errors = [],
        public array $warnings = [],
        public array $metadata = [],
    ) {
    }

    /** @return list<string> */
    public function js(): array
    {
        return $this->jsCode ?? [];
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function hasWarnings(): bool
    {
        return $this->warnings !== [];
    }

    public function firstError(): ?ErrorDetail
    {
        return $this->errors[0] ?? null;
    }

    /** @return array{success: bool, jsCode: list<string>|null, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, metadata: array<string, int>} */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'jsCode' => $this->jsCode,
            'errors' => array_map(static fn (ErrorDetail $e): array => $e->toArray(), $this->errors),
            'warnings' => array_map(static fn (WarningDetail $w): array => $w->toArray(), $this->warnings),
            'metadata' => $this->metadata,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function __toString(): string
    {
        if (!$this->success) {
            return '✗ Compilation failed - ' . count($this->errors) . ' error(s)';
        }
        $msg = '✓ Compilation successful';
        if ($this->jsCode !== null && $this->jsCode !== []) {
            $msg .= ' - ' . count($this->jsCode) . ' statements generated';
        }
        if ($this->warnings !== []) {
            $msg .= ' (' . count($this->warnings) . ' warnings)';
        }
        return $msg;
    }
}
