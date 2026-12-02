<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** Lenient JSON handling for LLM output (ports of crawl4ai utils helpers). */
final class Json
{
    /** crawl4ai _strip_markdown_fences. */
    public static function stripFences(string $text): string
    {
        return trim((string) preg_replace('/^```(?:[a-zA-Z0-9_-]+)?\s*|```$/m', '', trim($text)));
    }

    /** Decode JSON from LLM text: fences stripped; falls back to the first balanced {...} / [...] block. */
    public static function decode(string $text): mixed
    {
        $clean = self::stripFences($text);
        if ($clean === '') {
            return null;
        }
        try {
            return json_decode($clean, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
        }
        $block = self::firstBlock($clean);
        if ($block !== null) {
            try {
                return json_decode($block, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
            }
        }
        return null;
    }

    /** crawl4ai extract_xml_data: the longest <tag>...</tag> content, or "". */
    public static function xml(string $tag, string $text): string
    {
        $t = preg_quote($tag, '/');
        if (!preg_match_all('/<' . $t . '>((?:(?!<' . $t . '>).)*)<\/' . $t . '>/s', $text, $m)) {
            return '';
        }
        $longest = '';
        foreach ($m[1] as $content) {
            if (strlen($content) > strlen($longest)) {
                $longest = $content;
            }
        }
        return trim($longest);
    }

    /**
     * crawl4ai split_and_parse_json_objects: salvage objects from a broken JSON array.
     * @return array{0: list<mixed>, 1: list<string>} [parsed, unparsed]
     */
    public static function splitObjects(string $json): array
    {
        $json = trim($json);
        if (str_starts_with($json, '[') && str_ends_with($json, ']')) {
            $json = trim(substr($json, 1, -1));
        }
        $segments = [];
        $depth = 0;
        $start = 0;
        $inString = false;
        for ($i = 0, $n = strlen($json); $i < $n; ++$i) {
            $c = $json[$i];
            if ($inString) {
                if ($c === '\\') {
                    ++$i;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"') {
                $inString = $depth > 0;
            } elseif ($c === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                ++$depth;
            } elseif ($c === '}' && $depth > 0) {
                if (--$depth === 0) {
                    $segments[] = substr($json, $start, $i - $start + 1);
                }
            }
        }
        $parsed = [];
        $unparsed = [];
        foreach ($segments as $segment) {
            $value = json_decode($segment, true);
            if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
                $unparsed[] = $segment;
            } else {
                $parsed[] = $value;
            }
        }
        return [$parsed, $unparsed];
    }

    /** crawl4ai escape_json_string. */
    public static function escape(string $s): string
    {
        $s = strtr($s, ['\\' => '\\\\', '"' => '\\"', "\x08" => '\\b', "\f" => '\\f', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
        return (string) preg_replace_callback('/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/', static fn ($m) => sprintf('\\u%04x', mb_ord($m[0], 'UTF-8') ?: ord($m[0])), $s);
    }

    /** crawl4ai sanitize_html: escape quotes. */
    public static function sanitizeHtml(string $html): string
    {
        return strtr($html, ['"' => '\\"', "'" => "\\'"]);
    }

    public static function encode(mixed $value, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);
        return (string) json_encode($value, $flags);
    }

    private static function firstBlock(string $text): ?string
    {
        $len = strlen($text);
        for ($i = 0; $i < $len; ++$i) {
            $open = $text[$i];
            if ($open !== '{' && $open !== '[') {
                continue;
            }
            $close = $open === '{' ? '}' : ']';
            $depth = 0;
            $inString = false;
            for ($j = $i; $j < $len; ++$j) {
                $c = $text[$j];
                if ($inString) {
                    if ($c === '\\') {
                        ++$j;
                    } elseif ($c === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === $open) {
                    ++$depth;
                } elseif ($c === $close && --$depth === 0) {
                    return substr($text, $i, $j - $i + 1);
                }
            }
            return null;
        }
        return null;
    }
}
