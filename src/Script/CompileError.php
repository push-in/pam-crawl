<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** Thrown by Crawler::script() and the CLI when a C4A-Script does not compile. */
final class CompileError extends \InvalidArgumentException
{
    public function __construct(public readonly CompileResult $result)
    {
        $error = $result->firstError();
        $message = 'C4A-Script compile error';
        if ($error !== null) {
            $message .= " [{$error->code}] at line {$error->line}, column {$error->column}: {$error->message}";
            $fixes = array_map(static fn (Suggestion $s): string => $s->message . ($s->fix !== null && $s->fix !== '' ? " ({$s->fix})" : ''), $error->suggestions);
            if ($fixes !== []) {
                $message .= '. ' . implode('; ', $fixes);
            }
        }
        parent::__construct($message);
    }

    public function error(): ?ErrorDetail
    {
        return $this->result->firstError();
    }
}
