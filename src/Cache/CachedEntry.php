<?php

declare(strict_types=1);

namespace Pam\Crawl\Cache;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;

final readonly class CachedEntry
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        public string $url,
        public string $finalUrl,
        public int $status,
        public array $headers,
        public string $body,
        public float $storedAt,
    ) {
    }

    public function age(): float
    {
        return microtime(true) - $this->storedAt;
    }

    /** @return array<string, string> conditional request headers */
    public function validators(): array
    {
        $out = [];
        if (isset($this->headers['etag'][0])) {
            $out['if-none-match'] = $this->headers['etag'][0];
        }
        if (isset($this->headers['last-modified'][0])) {
            $out['if-modified-since'] = $this->headers['last-modified'][0];
        }
        return $out;
    }

    public function toResponse(Request $request): Response
    {
        return new Response($request, $this->finalUrl, $this->status, $this->headers, $this->body, 0.0, null, true);
    }
}
