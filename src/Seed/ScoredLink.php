<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Result\Link;

/** A page link enriched by LinkPreview: target head + intrinsic / contextual / total scores. */
final readonly class ScoredLink implements \JsonSerializable
{
    public string $url;

    public function __construct(
        public Link $link,
        public ?Head $head = null,
        public SeedStatus $status = SeedStatus::Unknown,
        /** link quality from text / URL / attributes / page terms, 0..10 */
        public float $intrinsicScore = 0.0,
        /** min-max normalized BM25 of the target head against the query, 0..1 */
        public ?float $contextualScore = null,
        /** 0.7 * intrinsic + 0.3 * min(contextual * 10, 10) with a query, else intrinsic; 0..10 */
        public float $totalScore = 0.0,
        public ?string $error = null,
        /** URL after redirects, when different */
        public ?string $finalUrl = null,
    ) {
        $this->url = $link->url;
    }

    /**
     * @param array{link?: Link, head?: ?Head, status?: SeedStatus, intrinsicScore?: float,
     *     contextualScore?: ?float, totalScore?: float, error?: ?string, finalUrl?: ?string} $changes
     */
    public function with(array $changes): self
    {
        foreach (array_keys(array_diff_key($changes, array_flip(['link', 'head', 'status', 'intrinsicScore', 'contextualScore', 'totalScore', 'error', 'finalUrl']))) as $unknown) {
            throw new \Error('Unknown named parameter $' . $unknown);
        }
        return new self(
            link: $changes['link'] ?? $this->link,
            head: array_key_exists('head', $changes) ? $changes['head'] : $this->head,
            status: $changes['status'] ?? $this->status,
            intrinsicScore: $changes['intrinsicScore'] ?? $this->intrinsicScore,
            contextualScore: array_key_exists('contextualScore', $changes) ? $changes['contextualScore'] : $this->contextualScore,
            totalScore: $changes['totalScore'] ?? $this->totalScore,
            error: array_key_exists('error', $changes) ? $changes['error'] : $this->error,
            finalUrl: array_key_exists('finalUrl', $changes) ? $changes['finalUrl'] : $this->finalUrl,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'href' => $this->link->url,
            'text' => $this->link->text,
            'title' => $this->link->title,
            'internal' => $this->link->internal,
            'head_data' => $this->head?->toArray() ?? [],
            'head_extraction_status' => $this->status->value,
            'head_extraction_error' => $this->error,
            'intrinsic_score' => $this->intrinsicScore,
            'contextual_score' => $this->contextualScore,
            'total_score' => $this->totalScore,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $head = is_array($data['head_data'] ?? null) && $data['head_data'] !== [] ? Head::fromArray(Data::map($data['head_data'])) : null;
        return new self(
            new Link(Data::str($data['href'] ?? ''), Data::str($data['text'] ?? ''), Data::str($data['title'] ?? ''), internal: (bool) ($data['internal'] ?? true)),
            $head,
            SeedStatus::tryFrom(Data::str($data['head_extraction_status'] ?? '')) ?? SeedStatus::Unknown,
            Data::float($data['intrinsic_score'] ?? 0.0),
            isset($data['contextual_score']) ? Data::float($data['contextual_score']) : null,
            Data::float($data['total_score'] ?? 0.0),
            isset($data['head_extraction_error']) ? Data::str($data['head_extraction_error']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
