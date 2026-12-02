<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Json;
use Pam\Crawl\Page;

/**
 * crawl4ai RegexExtractionStrategy: zero-LLM extraction of common entities.
 *
 *   $hits = new RegexExtractor(RegexExtractor::EMAIL | RegexExtractor::URL)->extract($page);
 *   // [['url' => ..., 'label' => 'email', 'value' => 'a@b.co', 'span' => [12, 18]], ...]
 *
 * Built-in patterns and labels are identical to crawl4ai (case-insensitive, multiline,
 * Unicode-aware like Python 3 `re`). Spans are character offsets, as in Python.
 */
final readonly class RegexExtractor
{
    public const int NOTHING = 0;
    public const int EMAIL = 1 << 0;
    public const int PHONE_INTL = 1 << 1;
    public const int PHONE_US = 1 << 2;
    public const int URL = 1 << 3;
    public const int IPV4 = 1 << 4;
    public const int IPV6 = 1 << 5;
    public const int UUID = 1 << 6;
    public const int CURRENCY = 1 << 7;
    public const int PERCENTAGE = 1 << 8;
    public const int NUMBER = 1 << 9;
    public const int DATE_ISO = 1 << 10;
    public const int DATE_US = 1 << 11;
    public const int TIME_24H = 1 << 12;
    public const int POSTAL_US = 1 << 13;
    public const int POSTAL_UK = 1 << 14;
    public const int HTML_COLOR_HEX = 1 << 15;
    public const int TWITTER_HANDLE = 1 << 16;
    public const int HASHTAG = 1 << 17;
    public const int MAC_ADDR = 1 << 18;
    public const int IBAN = 1 << 19;
    public const int CREDIT_CARD = 1 << 20;
    public const int ALL = (1 << 21) - 1;

    /** label => [flag, Python regex] — verbatim from crawl4ai DEFAULT_PATTERNS. */
    public const array DEFAULT_PATTERNS = [
        // Communication
        'email' => [self::EMAIL, '[\w.+-]+@[\w-]+\.[\w.-]+'],
        'phone_intl' => [self::PHONE_INTL, '\+?\d[\d .()-]{7,}\d'],
        'phone_us' => [self::PHONE_US, '\(?\d{3}\)?[ -. ]?\d{3}[ -. ]?\d{4}'],
        // Web
        'url' => [self::URL, 'https?://[^\s"\'<>]+'],
        'ipv4' => [self::IPV4, '(?:\d{1,3}\.){3}\d{1,3}'],
        'ipv6' => [self::IPV6, '[A-F0-9]{1,4}(?::[A-F0-9]{1,4}){7}'],
        // IDs
        'uuid' => [self::UUID, '[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}'],
        // Money / numbers
        'currency' => [self::CURRENCY, '(?:USD|EUR|RM|\$|€|£)\s?\d+(?:[.,]\d{2})?'],
        'percentage' => [self::PERCENTAGE, '\d+(?:\.\d+)?%'],
        'number' => [self::NUMBER, '\b\d{1,3}(?:[,.\s]\d{3})*(?:\.\d+)?\b'],
        // Dates / Times
        'date_iso' => [self::DATE_ISO, '\d{4}-\d{2}-\d{2}'],
        'date_us' => [self::DATE_US, '\d{1,2}/\d{1,2}/\d{2,4}'],
        'time_24h' => [self::TIME_24H, '\b(?:[01]?\d|2[0-3]):[0-5]\d(?:[:.][0-5]\d)?\b'],
        // Misc
        'postal_us' => [self::POSTAL_US, '\b\d{5}(?:-\d{4})?\b'],
        'postal_uk' => [self::POSTAL_UK, '\b[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}\b'],
        'html_color_hex' => [self::HTML_COLOR_HEX, '#[0-9A-Fa-f]{6}\b'],
        'twitter_handle' => [self::TWITTER_HANDLE, '@[\w]{1,15}'],
        'hashtag' => [self::HASHTAG, '#[\w-]+'],
        'mac_addr' => [self::MAC_ADDR, '(?:[0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}'],
        'iban' => [self::IBAN, '[A-Z]{2}\d{2}[A-Z0-9]{11,30}'],
        'credit_card' => [self::CREDIT_CARD, '\b(?:4\d{12}(?:\d{3})?|5[1-5]\d{14}|3[47]\d{13}|6(?:011|5\d{2})\d{12})\b'],
    ];

    /** @var array<string, string> label => compiled PCRE */
    public array $patterns;
    public Input $input;

    /**
     * @param int $patterns bitmask of built-ins (EMAIL | URL ...)
     * @param array<string, string>|list<array{0: string, 1: string}> $custom extra/overriding Python-style patterns
     */
    public function __construct(int $patterns = self::NOTHING, array $custom = [], Input|string $input = Input::FitHtml)
    {
        $merged = [];
        foreach (self::DEFAULT_PATTERNS as $label => [$flag, $regex]) {
            if ($patterns & $flag) {
                $merged[$label] = $regex;
            }
        }
        foreach ($custom as $key => $value) {
            if (is_array($value)) {
                [$label, $regex] = $value;
            } else {
                [$label, $regex] = [(string) $key, $value];
            }
            $merged[$label] = $regex;
        }
        $compiled = [];
        foreach ($merged as $label => $regex) {
            $pcre = self::compile($regex);
            if (@preg_match($pcre, '') === false) {
                throw new \InvalidArgumentException("Regex for '$label' does not compile: " . preg_last_error_msg());
            }
            $compiled[$label] = $pcre;
        }
        $this->patterns = $compiled;
        $this->input = Input::of($input);
    }

    /** @return list<array{url: string, label: string, value: string, span: array{0: int, 1: int}}> */
    public function extract(Page $page): array
    {
        return $this->extractString($this->input->read($page), $page->url);
    }

    /** @return list<array{url: string, label: string, value: string, span: array{0: int, 1: int}}> */
    public function extractString(string $content, string $url = ''): array
    {
        $out = [];
        $ascii = !preg_match('/[^\x00-\x7F]/', $content);
        foreach ($this->patterns as $label => $pcre) {
            if (!preg_match_all($pcre, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            // byte offsets -> character offsets, incrementally (matches are in order)
            $byte = 0;
            $chars = 0;
            foreach ($matches as $m) {
                [$value, $offset] = $m[0];
                if (!$ascii) {
                    $chars += mb_strlen(substr($content, $byte, $offset - $byte), 'UTF-8');
                    $byte = $offset;
                    $start = $chars;
                    $end = $start + mb_strlen($value, 'UTF-8');
                } else {
                    $start = $offset;
                    $end = $offset + strlen($value);
                }
                $out[] = ['url' => $url, 'label' => $label, 'value' => $value, 'span' => [$start, $end]];
            }
        }
        return $out;
    }

    /** Python `re` (IGNORECASE | MULTILINE, Unicode classes) to PCRE. */
    public static function compile(string $regex): string
    {
        return '~(*UCP)' . preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $regex) . '~imu';
    }

    /**
     * Fix common JSON-escape mistakes in LLM/hand-written patterns (crawl4ai _sanitize_schema).
     * @param array<string, string> $patterns
     * @return array<string, string>
     */
    public static function sanitize(array $patterns): array
    {
        $safe = [];
        foreach ($patterns as $label => $pattern) {
            $pattern = str_replace("\x08", '\b', $pattern);
            $pattern = (string) preg_replace_callback('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', static fn ($m) => sprintf('\x%02x', ord($m[0])), $pattern);
            if (@preg_match(self::compile($pattern), '') === false) {
                throw new \InvalidArgumentException("Regex for '$label' won't compile: " . preg_last_error_msg());
            }
            $safe[$label] = $pattern;
        }
        return $safe;
    }

    /**
     * crawl4ai RegexExtractionStrategy.generate_pattern: ask an LLM once for a page-specific
     * regex, then reuse it for free. Returns [label => pattern] for `custom:`.
     *
     * @param list<string> $examples
     * @return array<string, string>
     */
    public static function generatePattern(string $label, string $html, Client|Config $llm, ?string $query = null, array $examples = []): array
    {
        $client = $llm instanceof Client ? $llm : new Client($llm);
        $system = "You are an expert Python-regex engineer.\n"
            . "Return **one** JSON object whose single key is exactly \"$label\", "
            . "and whose value is a raw-string regex pattern that works with "
            . "the standard `re` module in Python.\n\n"
            . "Strict rules (obey every bullet):\n"
            . "• If a *user query* is supplied, treat it as the precise semantic target and optimise the "
            . "  pattern to capture ONLY text that answers that query. If the query conflicts with the "
            . "  sample HTML, the HTML wins.\n"
            . "• Tailor the pattern to the *sample HTML* – reproduce its exact punctuation, spacing, "
            . "  symbols, capitalisation, etc. Do **NOT** invent a generic form.\n"
            . "• Keep it minimal and fast: avoid unnecessary capturing, prefer non-capturing `(?: … )`, "
            . "  and guard against catastrophic backtracking.\n"
            . "• Anchor with `^`, `$`, or `\\b` only when it genuinely improves precision.\n"
            . "• Use inline flags like `(?i)` when needed; no verbose flag comments.\n"
            . "• Output must be valid JSON – no markdown, code fences, comments, or extra keys.\n"
            . "• The regex value must be a Python string literal: **double every backslash** "
            . "(e.g. `\\\\b`, `\\\\d`, `\\\\\\\\`).\n\n"
            . "Example valid output:\n"
            . "{\"$label\": \"(?:RM|rm)\\\\s?\\\\d{1,3}(?:,\\\\d{3})*(?:\\\\.\\\\d{2})?\"}";
        $parts = ['```html', mb_substr($html, 0, 5000), '```'];
        if ($query !== null && trim($query) !== '') {
            $parts[] = "\n\n## Query\n" . trim($query);
        }
        if ($examples !== []) {
            $parts[] = "## Examples\n" . implode("\n", array_slice($examples, 0, 20));
        }
        $raw = $client->chat($system . "\n\n" . implode("\n\n", $parts), ['json' => true])->text;
        $raw = str_replace("\x08", '\\b', $raw);
        $raw = (string) preg_replace('/(?<!\\\\)\\\\(?![\\\\u"])/', '\\\\\\\\', $raw);
        $data = Json::decode($raw);
        if (!is_array($data) || $data === []) {
            throw new \UnexpectedValueException('LLM did not return valid JSON: ' . mb_substr($raw, 0, 200));
        }
        return self::sanitize(array_map(static fn (mixed $v): string => is_scalar($v) || $v instanceof \Stringable ? (string) $v : (is_array($v) ? 'Array' : ''), $data));
    }
}
