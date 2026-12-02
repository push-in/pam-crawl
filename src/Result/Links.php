<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

/** @implements \IteratorAggregate<int, Link> */
final readonly class Links implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /**
     * @param list<Link> $internal
     * @param list<Link> $external
     */
    public function __construct(public array $internal = [], public array $external = [])
    {
    }

    /** @return \ArrayIterator<int, Link> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator([...$this->internal, ...$this->external]);
    }

    public function count(): int
    {
        return count($this->internal) + count($this->external);
    }

    /** @return list<string> */
    public function urls(bool $internalOnly = false): array
    {
        return array_map(static fn (Link $l): string => $l->url, $internalOnly ? $this->internal : [...$this->internal, ...$this->external]);
    }

    /** @return list<Link> links whose URL path matches a glob such as "/blog/*" */
    public function matching(string $glob): array
    {
        return array_values(array_filter([...$this->internal, ...$this->external], static fn (Link $l): bool => fnmatch($glob, (string) parse_url($l->url, PHP_URL_PATH)) || fnmatch($glob, $l->url)));
    }

    /** @return array<string, list<Link>> */
    public function jsonSerialize(): array
    {
        return ['internal' => $this->internal, 'external' => $this->external];
    }
}
