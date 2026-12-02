<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Dom\HTMLDocument;

/**
 * Parsed `<head>` of a page (crawl4ai `_parse_head` head_data): title, charset,
 * lang, meta map (lower-cased name/property/http-equiv => content), link map
 * (rel => list of {href, as, type, hreflang}) and JSON-LD blocks.
 *
 * The change-detection fingerprint (crawl4ai compute_head_fingerprint) is
 * computed once at parse time so the raw head HTML never has to be kept.
 */
final readonly class Head implements \JsonSerializable
{
    /**
     * @param array<string, string> $meta
     * @param array<string, list<array<string, string>>> $links
     * @param list<mixed> $jsonld
     */
    public function __construct(
        public ?string $title = null,
        public ?string $charset = null,
        public string $lang = '',
        public array $meta = [],
        public array $links = [],
        public array $jsonld = [],
        public string $hash = '',
    ) {
    }

    public static function parse(string $html): self
    {
        if (trim($html) === '') {
            return new self();
        }
        // a cut-off head still parses: the HTML5 parser closes what is open
        try {
            $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR | LIBXML_COMPACT | \Dom\HTML_NO_DEFAULT_NS);
        } catch (\Throwable) {
            return new self(hash: self::fingerprintOf($html));
        }
        $titleNode = $doc->querySelector('title');
        $title = $titleNode !== null ? trim($titleNode->textContent ?? '') : null;

        $meta = [];
        $charset = null;
        foreach ($doc->querySelectorAll('meta') as $el) {
            $key = $el->getAttribute('name') ?: $el->getAttribute('property') ?: $el->getAttribute('http-equiv');
            if ($key !== null && $key !== '') {
                $meta[strtolower($key)] = (string) $el->getAttribute('content');
            } elseif ($el->hasAttribute('charset')) {
                $charset = strtolower((string) $el->getAttribute('charset'));
            }
        }

        $links = [];
        foreach ($doc->querySelectorAll('link') as $el) {
            $rel = strtolower(trim((string) $el->getAttribute('rel')));
            if ($rel === '') {
                continue;
            }
            $entry = [];
            foreach (['href', 'as', 'type', 'hreflang'] as $attr) {
                if ($el->hasAttribute($attr)) {
                    $entry[$attr] = (string) $el->getAttribute($attr);
                }
            }
            foreach (preg_split('/\s+/', $rel, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $value) {
                $links[$value][] = $entry;
            }
        }

        $jsonld = [];
        foreach ($doc->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $text = trim($script->textContent ?? '');
            if ($text === '') {
                continue;
            }
            try {
                $jsonld[] = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
            }
        }

        $lang = (string) ($doc->documentElement?->getAttribute('lang') ?? '');
        return new self($title, $charset, $lang, $meta, $links, $jsonld, self::fingerprintOf($html));
    }

    /**
     * crawl4ai compute_head_fingerprint: xxh64 over the lower-cased title and the
     * description / last-modified / og:title / og:description / og:image /
     * og:updated_time / article:modified_time meta values joined by "|".
     * Empty string when the head carries none of those signals.
     */
    public static function fingerprintOf(string $headHtml): string
    {
        if ($headHtml === '') {
            return '';
        }
        $lower = strtolower($headHtml);
        $signals = [];
        if (preg_match('#<title[^>]*>(.*?)</title>#s', $lower, $m)) {
            $signals[] = self::strip($m[1]);
        }
        $tags = [['name', 'description'], ['name', 'last-modified'], ['property', 'og:title'], ['property', 'og:description'],
            ['property', 'og:image'], ['property', 'og:updated_time'], ['property', 'article:modified_time']];
        foreach ($tags as [$attr, $value]) {
            $v = preg_quote($value, '#');
            if (preg_match('#<meta[^>]*' . $attr . '=["\']' . $v . '["\'][^>]*content=["\']([^"\']*)["\']#', $lower, $m)
                || preg_match('#<meta[^>]*content=["\']([^"\']*)["\'][^>]*' . $attr . '=["\']' . $v . '["\']#', $lower, $m)) {
                $signals[] = self::strip($m[1]);
            }
        }
        return $signals === [] ? '' : hash('xxh64', implode('|', $signals));
    }

    /** Fingerprint of the head this object was parsed from (see fingerprintOf). */
    public function fingerprint(): string
    {
        return $this->hash;
    }

    public function description(): string
    {
        return $this->meta['description'] ?? $this->meta['og:description'] ?? '';
    }

    public function canonical(): ?string
    {
        return $this->links['canonical'][0]['href'] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->title === null && $this->meta === [] && $this->links === [] && $this->jsonld === [];
    }

    /**
     * crawl4ai `_extract_text_context`: the text BM25 scores against a query
     * (title, description-like meta, OpenGraph/Twitter/Dublin Core, JSON-LD names).
     */
    public function textContext(): string
    {
        $parts = [];
        if ($this->title !== null && $this->title !== '') {
            $parts[] = $this->title;
        }
        foreach (['description', 'keywords', 'author', 'subject', 'summary', 'abstract', 'og:title', 'og:description',
            'og:site_name', 'article:tag', 'twitter:title', 'twitter:description', 'twitter:image:alt', 'dc.title',
            'dc.description', 'dc.subject', 'dc.creator'] as $key) {
            if (($this->meta[$key] ?? '') !== '') {
                $parts[] = $this->meta[$key];
            }
        }
        foreach ($this->jsonld as $block) {
            if (!is_array($block)) {
                continue;
            }
            foreach (['name', 'headline', 'description', 'abstract', 'keywords'] as $field) {
                $value = $block[$field] ?? null;
                if (is_string($value)) {
                    $parts[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_scalar($item) && (string) $item !== '') {
                            $parts[] = (string) $item;
                        }
                    }
                }
            }
            if (is_array($block['@graph'] ?? null)) {
                foreach ($block['@graph'] as $item) {
                    foreach (['name', 'headline', 'description'] as $field) {
                        if (is_array($item) && is_string($item[$field] ?? null)) {
                            $parts[] = $item[$field];
                        }
                    }
                }
            }
        }
        return implode(' ', array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /** @return array<string, mixed> crawl4ai head_data shape */
    public function toArray(): array
    {
        return ['title' => $this->title, 'charset' => $this->charset, 'lang' => $this->lang, 'meta' => $this->meta,
            'link' => $this->links, 'jsonld' => $this->jsonld, 'fingerprint' => $this->hash];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            is_string($data['title'] ?? null) ? $data['title'] : null,
            is_string($data['charset'] ?? null) ? $data['charset'] : null,
            is_string($data['lang'] ?? null) ? $data['lang'] : '',
            array_map(static fn (mixed $v): string => Data::str($v), Data::map($data['meta'] ?? null)),
            self::linksFrom($data['link'] ?? null),
            is_array($data['jsonld'] ?? null) ? array_values($data['jsonld']) : [],
            is_string($data['fingerprint'] ?? null) ? $data['fingerprint'] : '',
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array<string, list<array<string, string>>> rel => link attribute maps (cached head_data "link") */
    private static function linksFrom(mixed $data): array
    {
        $out = [];
        foreach (Data::map($data) as $rel => $entries) {
            $out[$rel] = array_map(
                static fn (mixed $entry): array => array_map(static fn (mixed $v): string => Data::str($v), Data::map($entry)),
                Data::items($entries),
            );
        }
        return $out;
    }

    private static function strip(string $s): string
    {
        // Python str.strip(): ASCII whitespace
        return trim($s, " \t\n\r\x0B\x0C");
    }
}
