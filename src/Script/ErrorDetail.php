<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** A compile error with location, source context and fix suggestions (crawl4ai ErrorDetail). */
final readonly class ErrorDetail
{
    /** @param list<Suggestion> $suggestions */
    public function __construct(
        public ErrorType $type,
        public string $code,
        public Severity $severity,
        public string $message,
        public int $line,
        public int $column,
        public string $sourceLine,
        public ?int $endLine = null,
        public ?int $endColumn = null,
        public ?string $lineBefore = null,
        public ?string $lineAfter = null,
        public array $suggestions = [],
        public ?string $documentationUrl = null,
    ) {
    }

    /** @return array<string, mixed> crawl4ai to_dict() shape */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'code' => $this->code,
            'severity' => $this->severity->value,
            'message' => $this->message,
            'location' => ['line' => $this->line, 'column' => $this->column, 'endLine' => $this->endLine, 'endColumn' => $this->endColumn],
            'context' => [
                'sourceLine' => $this->sourceLine,
                'lineBefore' => $this->lineBefore,
                'lineAfter' => $this->lineAfter,
                'marker' => ['start' => $this->column - 1, 'length' => $this->endColumn !== null ? $this->endColumn - $this->column : 1],
            ],
            'suggestions' => array_map(static fn (Suggestion $s): array => $s->toArray(), $this->suggestions),
            'documentationUrl' => $this->documentationUrl,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Terminal-friendly report with the offending line and a caret marker. */
    public function formattedMessage(): string
    {
        $rule = str_repeat('=', 60);
        $lines = ["\n" . $rule, ucfirst($this->type->value) . " Error [{$this->code}]", $rule,
            "Location: Line {$this->line}, Column {$this->column}", "Error: {$this->message}"];
        if ($this->sourceLine !== '') {
            $marker = str_repeat(' ', max(0, $this->column - 1)) . '^';
            if ($this->endColumn !== null) {
                $marker .= str_repeat('~', max(0, $this->endColumn - $this->column - 1));
            }
            $lines[] = "\nCode:";
            if ($this->lineBefore !== null && $this->lineBefore !== '') {
                $lines[] = sprintf('  %3d | %s', $this->line - 1, $this->lineBefore);
            }
            $lines[] = sprintf('  %3d | %s', $this->line, $this->sourceLine);
            $lines[] = '      | ' . $marker;
            if ($this->lineAfter !== null && $this->lineAfter !== '') {
                $lines[] = sprintf('  %3d | %s', $this->line + 1, $this->lineAfter);
            }
        }
        if ($this->suggestions !== []) {
            $lines[] = "\nSuggestions:";
            foreach ($this->suggestions as $i => $s) {
                $lines[] = '  ' . ($i + 1) . '. ' . $s->message;
                if ($s->fix !== null && $s->fix !== '') {
                    $lines[] = '     Fix: ' . $s->fix;
                }
            }
        }
        $lines[] = $rule;
        return implode("\n", $lines);
    }

    public function simpleMessage(): string
    {
        return "Line {$this->line}: {$this->message}";
    }
}
