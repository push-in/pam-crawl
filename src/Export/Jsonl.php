<?php

declare(strict_types=1);

namespace Pam\Crawl\Export;

use Pam\Crawl\Page;

/**
 * Streaming JSONL sink, usable as a hook: ->onPage(new Jsonl('out.jsonl')).
 * Writes one page per line as it arrives; never buffers the crawl in memory.
 */
final class Jsonl
{
    /** @var resource */
    private $handle;

    /** @param (\Closure(Page): array<string, mixed>)|null $map */
    public function __construct(string $path, private readonly ?\Closure $map = null, private readonly bool $full = false)
    {
        $handle = $path === '-' ? fopen('php://stdout', 'w') : fopen($path, 'a');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$path}");
        }
        $this->handle = $handle;
    }

    public function __invoke(Page $page): void
    {
        $row = $this->map !== null ? ($this->map)($page) : $page->toArray($this->full);
        fwrite($this->handle, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}
