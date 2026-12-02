<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

final readonly class Response
{
    /** @param array<string, list<string>> $headers lower-cased names */
    public function __construct(
        public Request $request,
        public string $url,
        public int $status,
        public array $headers,
        public string $body,
        public float $elapsed,
        public ?string $error = null,
        public bool $fromCache = false,
        public string $httpVersion = '',
        public string $ip = '',
        public float $ttfb = 0.0,
        public ?string $file = null,
        public ?string $certificate = null,
        /**
         * Renderer artifacts: screenshot (PNG bytes), pdf (bytes), mhtml (string),
         * network (list), console (list), js (list of script results), renderer (name).
         * @var array<string, mixed>
         */
        public array $artifacts = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->error === null && $this->status >= 200 && $this->status < 300;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function contentType(): string
    {
        return strtolower(trim(explode(';', $this->header('content-type') ?? '')[0]));
    }

    public function charset(): ?string
    {
        if (preg_match('/charset\s*=\s*["\']?([\w.:-]+)/i', $this->header('content-type') ?? '', $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    public function isHtml(): bool
    {
        $type = $this->contentType();
        if ($type === '' || $type === 'application/octet-stream' || str_starts_with($type, 'binary/')) {
            return (bool) preg_match('/^\s*(<!doctype html|<html|<head|<body)/i', substr($this->body, 0, 512));
        }
        return str_contains($type, 'html');
    }

    public static function failed(Request $request, string $error, int $status = 0): self
    {
        return new self($request, $request->url, $status, [], '', 0.0, $error);
    }
}
