<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/** Lazily pulls requests from any iterable, so huge URL lists are never held in memory. */
final class IterableSource implements Source
{
    private \Iterator $iterator;
    private bool $started = false;

    /** @param iterable<string|Request> $items */
    public function __construct(iterable $items, private readonly string $method = 'GET', private readonly ?string $body = null)
    {
        $this->iterator = $items instanceof \Iterator ? $items : (is_array($items) ? new \ArrayIterator($items) : new \IteratorIterator($items));
    }

    public function next(): ?Request
    {
        if ($this->started) {
            $this->iterator->next();
        } else {
            $this->iterator->rewind();
            $this->started = true;
        }
        if (!$this->iterator->valid()) {
            return null;
        }
        $item = $this->iterator->current();
        return $item instanceof Request ? $item : new Request(is_scalar($item) || $item instanceof \Stringable ? (string) $item : '', $this->method, $this->body);
    }
}
