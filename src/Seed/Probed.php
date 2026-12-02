<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** Result of a Probe. `body` is decoded (gzip/br/zstd) and capped by the probe's limits. */
final readonly class Probed
{
    /** @param array<string, list<string>> $headers lower-cased names, final response only */
    public function __construct(
        public Probe $probe,
        public string $url,
        public int $status,
        public array $headers = [],
        public string $body = '',
        public ?string $error = null,
        public int $errno = 0,
        public float $elapsed = 0.0,
        /** reading stopped early on purpose (</head> seen or byte cap) */
        public bool $truncated = false,
        public string $ip = '',
    ) {
    }

    /** crawl4ai: 2xx/3xx counts as valid; a bare connect is valid when it connected. */
    public function ok(): bool
    {
        if ($this->probe->connectOnly) {
            return $this->error === null;
        }
        return $this->error === null && $this->status >= 200 && $this->status < 400;
    }

    /** The host name resolved (even if the connection was then refused or timed out). */
    public function resolved(): bool
    {
        return $this->ip !== '' || $this->error === null;
    }

    /** Some HTTP answer came back (any status). */
    public function answered(): bool
    {
        return $this->status > 0;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }
}
