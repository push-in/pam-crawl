<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** A provider-ready HTTP request. */
final readonly class HttpRequest
{
    /**
     * @param non-empty-string $url
     * @param array<string, string> $headers
     * @param non-empty-string $method
     */
    public function __construct(
        public string $url,
        public string $body,
        public array $headers = [],
        public string $method = 'POST',
        public float $timeout = 120.0,
        public float $connectTimeout = 10.0,
    ) {
    }

    /** @return array<string, mixed> decoded JSON body */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        return is_array($data) ? $data : [];
    }

    /** Headers with credentials masked, for logs and debugging. */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), ['authorization', 'x-api-key', 'x-goog-api-key', 'api-key'], true)) {
                $headers[$name] = '***';
            }
        }
        return ['url' => $this->url, 'method' => $this->method, 'headers' => $headers, 'body' => $this->body];
    }
}
