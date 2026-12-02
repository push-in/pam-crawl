<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/**
 * Fingerprint of what a host answers for a URL that cannot exist (crawl4ai
 * Soft404Fingerprint). Only meaningful when that answer is a 200: then any
 * other 200 with the same first-2 KB hash or the same <title> is a soft 404.
 */
final readonly class Soft404
{
    public const int SAMPLE_BYTES = 2048;

    public function __construct(
        public int $status,
        public ?string $title,
        public int $contentLength,
        public string $bodyHash,
    ) {
    }

    public static function fromResponse(int $status, string $body, ?string $contentLength = null): self
    {
        $sample = substr($body, 0, self::SAMPLE_BYTES);
        return new self($status, self::title($sample), $contentLength !== null && is_numeric($contentLength) ? (int) $contentLength : -1, md5($sample));
    }

    /** Hosts answering real 404s need no soft-404 filtering. */
    public function relevant(): bool
    {
        return $this->status === 200;
    }

    public function matches(int $status, string $body): bool
    {
        if ($status !== 200) {
            return false;
        }
        $sample = substr($body, 0, self::SAMPLE_BYTES);
        if (md5($sample) === $this->bodyHash) {
            return true;
        }
        $title = self::title($sample);
        return $title !== null && $this->title !== null && $this->title !== '' && $title === $this->title;
    }

    private static function title(string $sample): ?string
    {
        return preg_match('#<title[^>]*>(.*?)</title>#is', $sample, $m) ? trim($m[1]) : null;
    }
}
