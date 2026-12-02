<?php

declare(strict_types=1);

namespace Pam\Crawl\Watch;

/** Line-level difference between two Markdown snapshots of a page. */
final readonly class Diff implements \JsonSerializable
{
    /**
     * @param list<string> $added
     * @param list<string> $removed
     */
    public function __construct(
        public string $url,
        public array $added,
        public array $removed,
        public ?string $previousAt,
        public string $currentAt,
        public bool $firstSeen = false,
    ) {
    }

    public static function between(string $url, string $before, string $after, ?string $previousAt, string $currentAt): self
    {
        $old = self::lines($before);
        $new = self::lines($after);
        $oldCounts = array_count_values($old);
        $newCounts = array_count_values($new);
        $added = [];
        foreach ($new as $line) {
            if (($oldCounts[$line] ?? 0) > 0) {
                --$oldCounts[$line];
            } else {
                $added[] = $line;
            }
        }
        $removed = [];
        foreach ($old as $line) {
            if (($newCounts[$line] ?? 0) > 0) {
                --$newCounts[$line];
            } else {
                $removed[] = $line;
            }
        }
        return new self($url, $added, $removed, $previousAt, $currentAt);
    }

    public function changed(): bool
    {
        return $this->added !== [] || $this->removed !== [];
    }

    public function summary(int $maxLines = 6): string
    {
        if ($this->firstSeen) {
            return "{$this->url}: first snapshot";
        }
        $out = sprintf('%s: +%d / -%d lines', $this->url, count($this->added), count($this->removed));
        foreach (array_slice($this->added, 0, $maxLines) as $line) {
            $out .= "\n+ " . mb_strimwidth($line, 0, 160, '…');
        }
        foreach (array_slice($this->removed, 0, $maxLines) as $line) {
            $out .= "\n- " . mb_strimwidth($line, 0, 160, '…');
        }
        return $out;
    }

    /** @return list<string> */
    private static function lines(string $markdown): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $markdown) ?: []), static fn ($l) => $l !== ''));
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
