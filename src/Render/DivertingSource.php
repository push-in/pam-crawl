<?php

declare(strict_types=1);

namespace Pam\Crawl\Render;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Source;

/**
 * Wraps a request source and diverts requests for hosts known to need a
 * renderer, so they skip the useless plain-HTTP attempt. Bounded: at most
 * $max requests are held before the caller drains them.
 */
final class DivertingSource implements Source
{
    /** @var array<string, true> */
    private array $hosts = [];
    /** @var list<Request> */
    private array $diverted = [];

    public function __construct(private readonly Source $inner, private readonly int $max = 64)
    {
    }

    public function next(): ?Request
    {
        while (count($this->diverted) < $this->max && ($request = $this->inner->next()) !== null) {
            if (!isset($this->hosts[$request->host()])) {
                return $request;
            }
            $this->diverted[] = $request;
        }
        return null;
    }

    public function learn(string $host): void
    {
        if (count($this->hosts) < 10_000) {
            $this->hosts[$host] = true;
        }
    }

    public function hasDiverted(): bool
    {
        return $this->diverted !== [];
    }

    /** @return list<Request> */
    public function drain(): array
    {
        $out = $this->diverted;
        $this->diverted = [];
        return $out;
    }
}
