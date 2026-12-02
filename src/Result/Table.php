<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

final readonly class Table implements \JsonSerializable
{
    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function __construct(
        public array $headers,
        public array $rows,
        public string $caption = '',
        public string $summary = '',
        public float $score = 0.0,
    ) {
    }

    /** @return list<array<string, string>>|list<list<string>> rows keyed by header (positional when there are no headers) */
    public function toArray(): array
    {
        if ($this->headers === []) {
            return $this->rows;
        }
        $keys = [];
        foreach ($this->headers as $i => $h) {
            $key = $h !== '' ? $h : 'col' . ($i + 1);
            $keys[] = isset(array_flip($keys)[$key]) ? $key . '_' . ($i + 1) : $key;
        }
        $width = count($keys);
        return array_map(static fn (array $r): array => array_combine($keys, array_pad(array_slice($r, 0, $width), $width, '')), $this->rows);
    }

    public function toCsv(string $separator = ','): string
    {
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            return '';
        }
        if ($this->headers !== []) {
            fputcsv($stream, $this->headers, $separator, '"', '');
        }
        foreach ($this->rows as $row) {
            fputcsv($stream, $row, $separator, '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    public function toMarkdown(): string
    {
        $width = max(count($this->headers), ...array_map('count', $this->rows ?: [[]]));
        if ($width === 0) {
            return '';
        }
        $esc = static fn (array $r): string => '| ' . implode(' | ', array_map(static fn ($c) => str_replace('|', '\|', (string) $c), array_pad($r, $width, ''))) . ' |';
        $lines = [$esc($this->headers ?: array_fill(0, $width, '')), '|' . str_repeat(' --- |', $width)];
        foreach ($this->rows as $row) {
            $lines[] = $esc($row);
        }
        return implode("\n", $lines) . "\n";
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['headers' => $this->headers, 'rows' => $this->rows, 'caption' => $this->caption, 'summary' => $this->summary, 'score' => $this->score];
    }
}
