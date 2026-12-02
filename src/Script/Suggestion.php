<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** A suggestion for fixing a compile error (crawl4ai Suggestion). */
final readonly class Suggestion
{
    public function __construct(public string $message, public ?string $fix = null)
    {
    }

    /** @return array{message: string, fix: ?string} */
    public function toArray(): array
    {
        return ['message' => $this->message, 'fix' => $this->fix];
    }
}
