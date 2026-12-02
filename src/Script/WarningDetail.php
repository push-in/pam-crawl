<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

final readonly class WarningDetail
{
    public function __construct(public string $code, public string $message, public int $line, public int $column)
    {
    }

    /** @return array{code: string, message: string, line: int, column: int} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message, 'line' => $this->line, 'column' => $this->column];
    }
}
