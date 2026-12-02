<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/** @internal */
final readonly class Proc
{
    /** @param list<Cmd> $body */
    public function __construct(public string $name, public array $body)
    {
    }
}
