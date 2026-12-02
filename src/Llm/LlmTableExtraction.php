<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Dom\Element;
use Dom\HTMLDocument;
use Pam\Crawl\Extract\Select;
use Pam\Crawl\Page;

/**
 * crawl4ai LLMTableExtraction: an LLM turns messy HTML tables (rowspan/colspan, nested,
 * header-less) into {headers, rows, caption, summary, metadata}. Tables larger than
 * `chunkTokenThreshold` are split into row chunks (header repeated) processed in parallel
 * and merged back; unlike crawl4ai every large table is chunked, not only the first.
 *
 * @phpstan-type Table array{headers: list<mixed>, rows: list<list<mixed>>, caption: string, summary: string, metadata: array<string, mixed>}
 */
final class LlmTableExtraction
{
    private const string FORCE_ALL = "\n\n MAKE SURE TO EXTRACT ALL DATA, DO NOT LEAVE ANYTHING FOR BRAVITY, YOUR GOAL IS TO RETURN ALL, NO MATTER HOW LONG IS DATA";

    public private(set) TokenUsage $usage;
    private readonly Client $client;

    /** @param array<string, mixed> $options extra Client::chat options */
    public function __construct(
        Client|Config $llm,
        public readonly ?string $selector = null,
        public readonly int $maxTries = 3,
        public readonly bool $chunking = true,
        public readonly int $chunkTokenThreshold = 3000,
        public readonly int $minRowsPerChunk = 10,
        public readonly int $maxParallelChunks = 5,
        private readonly array $options = [],
    ) {
        $this->client = Client::of($llm);
        $this->usage = new TokenUsage();
    }

    /** @return list<Table> */
    public function extract(Page|string $source): array
    {
        $doc = $source instanceof Page ? $source->document : HTMLDocument::createFromString($source === '' ? '<html></html>' : $source, LIBXML_NOERROR);
        $root = $doc->body ?? $doc->documentElement;
        if ($root === null) {
            return [];
        }
        $scopes = $this->selector !== null ? Select::all($doc, $this->selector) : [$root];
        $html = implode('', array_map(static fn ($n) => $n instanceof Element ? \Pam\Crawl\Html\Dom::outerHtml($n) : '', $scopes));
        if (stripos($html, '<table') === false) {
            return [];
        }
        if (!$this->chunking || self::tokens($html) <= $this->chunkTokenThreshold) {
            return $this->whole($html);
        }
        // chunked path: one job per table, large tables split into row chunks
        $jobs = [];
        foreach ($scopes as $scope) {
            if (!$scope instanceof Element) {
                continue;
            }
            $tables = $scope->localName === 'table' ? [$scope] : iterator_to_array($scope->querySelectorAll('table'), false);
            foreach ($tables as $table) {
                if ($table->parentElement?->closest('table') !== null) {
                    continue; // nested tables travel with their parent
                }
                $jobs[] = self::tokens(\Pam\Crawl\Html\Dom::outerHtml($table)) > $this->chunkTokenThreshold ? $this->chunks($table) : [[\Pam\Crawl\Html\Dom::outerHtml($table), true]];
            }
        }
        $prompts = [];
        $owner = [];
        foreach ($jobs as $j => $chunks) {
            foreach ($chunks as $c => [$chunkHtml, $hasHeaders]) {
                $prompts[] = count($chunks) === 1
                    ? $this->wholePrompt($chunkHtml)
                    : $this->chunkPrompt($chunkHtml, $c, count($chunks), $hasHeaders);
                $owner[] = [$j, $c, count($chunks)];
            }
        }
        $results = $this->ask($prompts, $this->maxParallelChunks);
        $tables = [];
        $merged = [];
        foreach ($results as $k => $found) {
            [$j, $c, $total] = $owner[$k];
            if ($total === 1) {
                array_push($tables, ...$found);
            } elseif ($found !== []) {
                $merged[$j][$c] = $found[0];
            }
        }
        foreach ($merged as $parts) {
            ksort($parts);
            $first = array_shift($parts);
            foreach ($parts as $part) {
                array_push($first['rows'], ...$part['rows']);
            }
            $first['metadata']['row_count'] = count($first['rows']);
            $first['metadata']['chunked'] = true;
            $first['metadata']['chunk_count'] = count($parts) + 1;
            $tables[] = $first;
        }
        return $tables;
    }

    /** @return list<Table> */
    private function whole(string $html): array
    {
        return $this->ask([$this->wholePrompt($html)], 1)[0];
    }

    private function wholePrompt(string $html): string
    {
        $user = "GENERATE THE TABULATED DATA from the following HTML content:\n\n```html\n" . Json::sanitizeHtml($html)
            . "\n```\n\nReturn only a JSON array of extracted tables following the specified format.";
        return Prompts::TABLE_EXTRACTION_PROMPT . "\n\n" . $user . self::FORCE_ALL;
    }

    private function chunkPrompt(string $html, int $index, int $total, bool $hasHeaders): string
    {
        $headerContext = $hasHeaders ? '' : "\nIMPORTANT: This table has NO headers. Return an empty array for 'headers' field and extract all rows as data rows.";
        $user = "Extract table data from this HTML chunk.\nThis is part " . ($index + 1) . " of $total of a larger table.\n"
            . "Focus on extracting the data rows accurately.$headerContext\n\n```html\n" . Json::sanitizeHtml($html)
            . "\n```\n\nReturn only a JSON array of extracted tables following the specified format.";
        return Prompts::TABLE_EXTRACTION_PROMPT . "\n\n" . $user;
    }

    /**
     * Sends prompts (parallel), re-asking up to maxTries when the answer has no valid table.
     * @param list<string> $prompts
     * @return list<list<Table>>
     */
    private function ask(array $prompts, int $concurrency): array
    {
        $results = array_fill(0, count($prompts), []);
        $pending = array_keys($prompts);
        for ($try = 1; $try <= max(1, $this->maxTries) && $pending !== []; ++$try) {
            $answers = $this->client->chatMany(array_map(static fn ($i) => $prompts[$i], $pending), $this->options + ['json' => true], max(1, $concurrency));
            $retry = [];
            foreach ($pending as $j => $i) {
                $answer = $answers[$j];
                if ($answer instanceof Completion) {
                    $this->usage = $this->usage->plus($answer->usage);
                    $tables = self::tables($answer->text);
                    if ($tables !== []) {
                        $results[$i] = $tables;
                        continue;
                    }
                }
                $retry[] = $i;
            }
            $pending = $retry;
        }
        return $results;
    }

    /**
     * Parses an LLM answer into validated tables.
     * @return list<Table>
     */
    public static function tables(string $text): array
    {
        $data = Json::decode($text);
        if (is_array($data) && !array_is_list($data)) {
            $data = $data['result'] ?? $data['tables'] ?? $data['data'] ?? [$data];
        }
        while (is_array($data) && count($data) === 1 && isset($data[0]) && is_array($data[0]) && array_is_list($data[0])) {
            $data = $data[0];
        }
        if (!is_array($data)) {
            return [];
        }
        if (!array_is_list($data)) {
            $data = [$data];
        }
        $out = [];
        foreach ($data as $table) {
            $valid = self::validate($table);
            if ($valid !== null) {
                $out[] = $valid;
            }
        }
        return $out;
    }

    /**
     * crawl4ai _validate_table_structure + _ensure_table_format.
     * @return Table|null
     */
    private static function validate(mixed $table): ?array
    {
        if (!is_array($table) || !isset($table['headers'], $table['rows']) || !is_array($table['headers']) || !is_array($table['rows'])) {
            return null;
        }
        $headers = $table['headers'];
        while (count($headers) === 1 && isset($headers[0]) && is_array($headers[0])) {
            $headers = $headers[0];
        }
        $rows = [];
        foreach ($table['rows'] as $row) {
            while (is_array($row) && count($row) === 1 && isset($row[0]) && is_array($row[0])) {
                $row = $row[0];
            }
            if (!is_array($row)) {
                return null;
            }
            $rows[] = array_values($row);
        }
        $headers = array_values($headers);
        $cols = count($headers);
        if ($cols > 0) {
            foreach ($rows as $i => $row) {
                $rows[$i] = count($row) < $cols ? array_pad($row, $cols, '') : array_slice($row, 0, $cols);
            }
        }
        $metadata = Value::map($table['metadata'] ?? null);
        $metadata += ['row_count' => count($rows), 'column_count' => $cols, 'has_headers' => $cols > 0];
        return [
            'headers' => $headers,
            'rows' => $rows,
            'caption' => Value::str($table['caption'] ?? ''),
            'summary' => Value::str($table['summary'] ?? ''),
            'metadata' => $metadata,
        ];
    }

    /** @return list<Element> */
    private static function rows(Element $table, string $selector): array
    {
        return array_values(array_filter(Select::all($table, $selector), static fn ($n) => $n instanceof Element));
    }

    /** @return list<array{0: string, 1: bool}> [chunk html, has headers] */
    private function chunks(Element $table): array
    {
        $header = self::rows($table, '> thead > tr');
        $body = [...self::rows($table, '> tbody > tr'), ...self::rows($table, '> tr')];
        $footer = self::rows($table, '> tfoot > tr');
        if ($header === [] && $body !== [] && $body[0]->querySelector('th') !== null && $body[0]->querySelector('td') === null) {
            $header = [array_shift($body)];
        }
        $headerHtml = implode('', array_map(static fn ($r) => \Pam\Crawl\Html\Dom::outerHtml($r), $header));
        $footerHtml = implode('', array_map(static fn ($r) => \Pam\Crawl\Html\Dom::outerHtml($r), $footer));
        $budget = max(1, $this->chunkTokenThreshold - self::tokens($headerHtml) - 50);
        $groups = [];
        $current = [];
        $size = 0;
        foreach ($body as $row) {
            $rowHtml = \Pam\Crawl\Html\Dom::outerHtml($row);
            $t = self::tokens($rowHtml);
            if ($current !== [] && $size + $t > $budget) {
                $groups[] = $current;
                $current = [];
                $size = 0;
            }
            $current[] = $rowHtml;
            $size += $t;
        }
        if ($current !== []) {
            $groups[] = $current;
        }
        // rebalance: a short tail joins the previous chunk
        $min = max(5, $this->minRowsPerChunk);
        if (count($groups) > 1 && count($groups[count($groups) - 1]) < $min) {
            $tail = array_pop($groups);
            array_push($groups[count($groups) - 1], ...$tail);
        }
        $out = [];
        foreach ($groups as $i => $rows) {
            $out[] = ['<table>' . ($headerHtml !== '' ? '<thead>' . $headerHtml . '</thead>' : '') . '<tbody>' . implode('', $rows) . '</tbody>'
                . ($i === count($groups) - 1 && $footerHtml !== '' ? '<tfoot>' . $footerHtml . '</tfoot>' : '') . '</table>', $headerHtml !== ''];
        }
        return $out ?: [[\Pam\Crawl\Html\Dom::outerHtml($table), true]];
    }

    private static function tokens(string $text): int
    {
        return intdiv(strlen($text), 4);
    }
}
