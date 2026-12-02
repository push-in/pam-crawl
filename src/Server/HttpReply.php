<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/** Transport-neutral response: a string body, or an iterable of chunks for streaming. */
final class HttpReply
{
    /**
     * @param array<string, string> $headers
     * @param string|iterable<string> $body
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string|iterable $body = '',
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, ['content-type' => 'application/json; charset=utf-8'], \Pam\Crawl\Api\Result::json($data));
    }

    public static function error(int $status, string $message): self
    {
        return self::json(['success' => false, 'error' => $message, 'detail' => $message], $status);
    }

    /** @param iterable<string> $lines */
    public static function ndjson(iterable $lines): self
    {
        return new self(200, ['content-type' => 'application/x-ndjson', 'cache-control' => 'no-cache', 'x-accel-buffering' => 'no'], $lines);
    }

    public static function text(string $text, string $type = 'text/plain; charset=utf-8', int $status = 200): self
    {
        return new self($status, ['content-type' => $type], $text);
    }

    /** Body as a string (drains a stream; tests and non-streaming transports). */
    public function contents(): string
    {
        if (is_string($this->body)) {
            return $this->body;
        }
        $out = '';
        foreach ($this->body as $chunk) {
            $out .= $chunk;
        }
        return $this->body = $out;
    }

    /** @return mixed decoded JSON body */
    public function data(): mixed
    {
        return json_decode($this->contents(), true);
    }
}
