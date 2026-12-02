<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/** Transport-neutral request, so the router is testable without the PAM runtime. */
final readonly class HttpRequest
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers lower-case names
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public string $body = '',
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    public static function json(string $method, string $path, array $body = [], array $headers = []): self
    {
        return new self($method, $path, [], ['content-type' => 'application/json'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
