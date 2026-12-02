<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** One discovered URL (crawl4ai seeder entry: url, status, head_data, relevance_score). */
final readonly class SeedUrl implements \JsonSerializable
{
    public function __construct(
        public string $url,
        public SeedStatus $status = SeedStatus::Unknown,
        public ?Head $head = null,
        public ?float $score = null,
        /** where it was found: "sitemap", "cc", "sitemap+probe", ... */
        public string $source = '',
        /** URL before redirects, when different */
        public ?string $originalUrl = null,
        public ?string $error = null,
    ) {
    }

    public function valid(): bool
    {
        return $this->status === SeedStatus::Valid;
    }

    public function host(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_HOST));
    }

    /**
     * @param array{url?: string, status?: SeedStatus, head?: ?Head, score?: ?float, source?: string,
     *     originalUrl?: ?string, error?: ?string} $changes
     */
    public function with(array $changes): self
    {
        foreach (array_keys(array_diff_key($changes, array_flip(['url', 'status', 'head', 'score', 'source', 'originalUrl', 'error']))) as $unknown) {
            throw new \Error('Unknown named parameter $' . $unknown);
        }
        return new self(
            url: $changes['url'] ?? $this->url,
            status: $changes['status'] ?? $this->status,
            head: array_key_exists('head', $changes) ? $changes['head'] : $this->head,
            score: array_key_exists('score', $changes) ? $changes['score'] : $this->score,
            source: $changes['source'] ?? $this->source,
            originalUrl: array_key_exists('originalUrl', $changes) ? $changes['originalUrl'] : $this->originalUrl,
            error: array_key_exists('error', $changes) ? $changes['error'] : $this->error,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'url' => $this->url,
            'original_url' => $this->originalUrl,
            'status' => $this->status->value,
            'source' => $this->source !== '' ? $this->source : null,
            'head_data' => $this->head?->toArray() ?? [],
            'relevance_score' => $this->score,
            'error' => $this->error,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $head = is_array($data['head_data'] ?? null) && $data['head_data'] !== [] ? Head::fromArray(Data::map($data['head_data'])) : null;
        return new self(
            Data::str($data['url'] ?? ''),
            SeedStatus::tryFrom(Data::str($data['status'] ?? '')) ?? SeedStatus::Unknown,
            $head,
            isset($data['relevance_score']) ? Data::float($data['relevance_score']) : null,
            Data::str($data['source'] ?? ''),
            isset($data['original_url']) ? Data::str($data['original_url']) : null,
            isset($data['error']) ? Data::str($data['error']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
