<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Content\Filter;
use Pam\Crawl\Page;

/** crawl4ai CrawlResult-compatible arrays for JSON output (CLI, server, MCP). */
final class Result
{
    /**
     * @param bool $html include raw `html` and `cleaned_html` (large; off by default)
     * @param mixed $extracted pre-computed extraction data (encoded as extracted_content like crawl4ai)
     * @return array<string, mixed>
     */
    public static function fromPage(Page $page, bool $html = false, ?Filter $fit = null, mixed $extracted = null): array
    {
        $data = [
            'url' => $page->url,
            'redirected_url' => $page->finalUrl,
            'success' => $page->ok,
            'status_code' => $page->status,
            'error_message' => $page->error,
            'depth' => $page->depth,
            'from_cache' => $page->fromCache,
            'elapsed' => round($page->elapsed, 4),
        ];
        if (!$page->response->isHtml() || $page->html === '') {
            $data['markdown'] = null;
            if ($html) {
                $data['html'] = mb_check_encoding($page->html, 'UTF-8') ? $page->html : null;
            }
            return $data + ['extracted_content' => self::encodeExtracted($extracted)];
        }
        $markdown = $page->markdown;
        $data['metadata'] = $page->meta;
        $data['markdown'] = [
            'raw_markdown' => $markdown->raw,
            'markdown_with_citations' => $markdown->withCitations,
            'references_markdown' => $markdown->references,
            'fit_markdown' => $fit === null ? $page->content->raw : $page->markdown(filter: $fit),
        ];
        $data['links'] = $page->links;
        $data['media'] = ['images' => $page->images, 'videos' => $page->videos, 'audios' => $page->audios];
        $data['tables'] = $page->tables;
        $data['json_ld'] = $page->jsonLd;
        if ($html) {
            $data['html'] = $page->html;
            $data['cleaned_html'] = $page->cleanedHtml;
        }
        $data['extracted_content'] = self::encodeExtracted($extracted);
        return $data;
    }

    private static function encodeExtracted(mixed $extracted): ?string
    {
        if ($extracted === null) {
            return null;
        }
        if (is_string($extracted)) {
            return $extracted;
        }
        $json = json_encode($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? null : $json;
    }

    /** JSON-encodes any result tree, tolerating invalid UTF-8 from odd pages. */
    public static function json(mixed $data, bool $pretty = false, bool $ascii = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
        $flags |= $ascii ? 0 : JSON_UNESCAPED_UNICODE;
        $flags |= $pretty ? JSON_PRETTY_PRINT : 0;
        return json_encode(self::plain($data), $flags);
    }

    /** Converts objects (JsonSerializable, DTOs) into plain arrays. */
    public static function plain(mixed $data): mixed
    {
        if ($data instanceof \JsonSerializable) {
            return self::plain($data->jsonSerialize());
        }
        if ($data instanceof \BackedEnum) {
            return $data->value;
        }
        if ($data instanceof \UnitEnum) {
            return $data->name;
        }
        if ($data instanceof \DateTimeInterface) {
            return $data->format(DATE_ATOM);
        }
        if ($data instanceof \stdClass) {
            return (object) array_map(self::plain(...), get_object_vars($data)); // keeps {} for empty objects
        }
        if (is_object($data)) {
            return array_map(self::plain(...), get_object_vars($data));
        }
        if (is_array($data)) {
            return array_map(self::plain(...), $data);
        }
        if (is_float($data) && !is_finite($data)) {
            return null;
        }
        return $data;
    }
}
