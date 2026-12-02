<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** One lightweight request for HeadFetcher: a head peek, a HEAD check, a bounded GET or a bare connect. */
final readonly class Probe
{
    public const int HEAD_BYTES = 65_536;

    /** @param array<string, string> $headers */
    public function __construct(
        public string $url,
        public string $method = 'GET',
        /** stop reading as soon as "</head>" arrives (crawl4ai _fetch_head) */
        public bool $untilHead = false,
        /** stop reading after this many (decoded) bytes; the transfer still counts as successful */
        public int $maxBytes = self::HEAD_BYTES,
        public bool $follow = true,
        public int $maxRedirects = 5,
        /** only resolve + connect (DNS / reachability check) */
        public bool $connectOnly = false,
        public array $headers = [],
        public ?float $timeout = null,
        /** caller bookkeeping carried to the result */
        public mixed $tag = null,
    ) {
    }

    public static function head(string $url, mixed $tag = null): self
    {
        return new self($url, untilHead: true, tag: $tag);
    }

    public static function check(string $url, bool $follow = true, mixed $tag = null): self
    {
        return new self($url, 'HEAD', follow: $follow, maxRedirects: $follow ? 5 : 0, tag: $tag);
    }

    public static function get(string $url, int $maxBytes = 5 * 1024 * 1024, mixed $tag = null, ?float $timeout = null): self
    {
        return new self($url, maxBytes: $maxBytes, tag: $tag, timeout: $timeout);
    }

    public static function connect(string $url, mixed $tag = null, ?float $timeout = null): self
    {
        return new self($url, connectOnly: true, tag: $tag, timeout: $timeout);
    }

    /**
     * @param array{url?: string, method?: string, untilHead?: bool, maxBytes?: int, follow?: bool,
     *     maxRedirects?: int, connectOnly?: bool, headers?: array<string, string>, timeout?: ?float, tag?: mixed} $changes
     */
    public function with(array $changes): self
    {
        foreach (array_keys(array_diff_key($changes, array_flip(['url', 'method', 'untilHead', 'maxBytes', 'follow', 'maxRedirects', 'connectOnly', 'headers', 'timeout', 'tag']))) as $unknown) {
            throw new \Error('Unknown named parameter $' . $unknown);
        }
        return new self(
            url: $changes['url'] ?? $this->url,
            method: $changes['method'] ?? $this->method,
            untilHead: $changes['untilHead'] ?? $this->untilHead,
            maxBytes: $changes['maxBytes'] ?? $this->maxBytes,
            follow: $changes['follow'] ?? $this->follow,
            maxRedirects: $changes['maxRedirects'] ?? $this->maxRedirects,
            connectOnly: $changes['connectOnly'] ?? $this->connectOnly,
            headers: $changes['headers'] ?? $this->headers,
            timeout: array_key_exists('timeout', $changes) ? $changes['timeout'] : $this->timeout,
            tag: array_key_exists('tag', $changes) ? $changes['tag'] : $this->tag,
        );
    }
}
