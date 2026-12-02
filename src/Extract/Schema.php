<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Page;

/**
 * crawl4ai JSON schema extraction (JsonCssExtractionStrategy / JsonXPathExtractionStrategy):
 *
 *   {"name": "Products", "baseSelector": "div.card", "baseFields": [...],
 *    "fields": [{"name": "title", "selector": "h2", "type": "text"},
 *               {"name": "price", "selector": ".price", "type": ["text", "regex"], "pattern": "([\\d.]+)"},
 *               {"name": "url", "selector": "a", "type": "attribute", "attribute": "href"},
 *               {"name": "tags", "selector": "li", "type": "list", "fields": [{"name": "tag", "type": "text"}]},
 *               {"name": "score", "source": "+ tr.subtext", "selector": ".score", "type": "text"}]}
 *
 * CSS and XPath selectors can be mixed: each selector is auto-detected. Relative CSS
 * (`> a`, `+ p`) works even though lexbor lacks :scope. Missing values are omitted
 * (or replaced by `default`), empty items are skipped.
 */
final readonly class Schema implements \JsonSerializable
{
    public const array TYPES = ['text', 'attribute', 'html', 'regex', 'nested', 'list', 'nested_list', 'computed'];
    private const array URL_ATTRS = ['href' => 1, 'src' => 1, 'data-src' => 1, 'action' => 1, 'poster' => 1, 'srcset' => 1];

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $baseFields
     */
    public function __construct(
        public string $name,
        public string $baseSelector,
        public array $fields,
        public array $baseFields = [],
        public bool $xpath = false,
        public bool $absoluteUrls = false,
    ) {
    }

    /** @param array<mixed> $schema */
    public static function fromArray(array $schema): self
    {
        $base = $schema['baseSelector'] ?? $schema['base_selector'] ?? null;
        if (!is_string($base) || trim($base) === '') {
            throw new \InvalidArgumentException('Schema needs a non-empty "baseSelector"');
        }
        $fields = $schema['fields'] ?? [];
        if (!is_array($fields)) {
            throw new \InvalidArgumentException('Schema "fields" must be a list');
        }
        $type = $schema['type'] ?? $schema['schemaType'] ?? '';
        $type = strtolower(is_scalar($type) ? (string) $type : '');
        $name = $schema['name'] ?? 'Schema';
        return new self(
            name: is_scalar($name) ? (string) $name : '',
            baseSelector: $base,
            fields: self::normalizeFields($fields, 'fields'),
            baseFields: self::normalizeFields($schema['baseFields'] ?? $schema['base_fields'] ?? [], 'baseFields'),
            xpath: $type === 'xpath' || ($type === '' && Select::isXPath($base)),
            absoluteUrls: (bool) ($schema['absoluteUrls'] ?? $schema['absolute_urls'] ?? false),
        );
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Schema JSON must be an object');
        }
        return self::fromArray($data);
    }

    /**
     * @param Page|HTMLDocument|Element|string $source a page, a parsed document/element or raw HTML
     * @return list<array<string, mixed>>
     */
    public function extract(Page|HTMLDocument|Element|string $source, string $baseUrl = ''): array
    {
        [$root, $baseUrl] = match (true) {
            $source instanceof Page => [$source->document, $source->baseUrl],
            is_string($source) => [HTMLDocument::createFromString($source === '' ? '<html></html>' : $source, LIBXML_NOERROR), $baseUrl],
            default => [$source, $baseUrl],
        };
        $out = [];
        foreach ($this->baseElements($root) as $element) {
            $item = [];
            foreach ($this->baseFields as $field) {
                $value = $this->guard($field, fn () => $this->single($element, $field, $baseUrl));
                if ($value !== null) {
                    $item[self::name($field)] = $value;
                }
            }
            $item += $this->item($element, $this->fields, $baseUrl);
            if (self::found($item, [...$this->baseFields, ...$this->fields])) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Skip empty items: unlike crawl4ai, an item made only of defaults, empty lists and
     * computed values (nothing actually matched) is dropped too.
     * @param array<string, mixed> $item
     * @param list<array<string, mixed>> $fields
     */
    private static function found(array $item, array $fields): bool
    {
        foreach ($fields as $field) {
            $name = self::name($field);
            if (!array_key_exists($name, $item) || $field['type'] === 'computed') {
                continue;
            }
            $value = $item[$name];
            if ($value !== [] && $value !== '' && (!array_key_exists('default', $field) || $value !== $field['default'])) {
                return true;
            }
        }
        return false;
    }

    /** @return list<Node> elements matched by baseSelector (throws on an invalid selector) */
    public function baseElements(Node $root): array
    {
        $nodes = Select::all($root, $this->baseSelector, $this->xpath);
        return array_values(array_filter($nodes, static fn (Node $n) => $n instanceof Element));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $strip = static function (array $fields) use (&$strip): array {
            $out = [];
            foreach ($fields as $field) {
                unset($field['function']);
                if (isset($field['fields'])) {
                    $field['fields'] = $strip($field['fields']);
                }
                $out[] = $field;
            }
            return $out;
        };
        $data = ['name' => $this->name, 'baseSelector' => $this->baseSelector];
        if ($this->baseFields !== []) {
            $data['baseFields'] = $strip($this->baseFields);
        }
        $data['fields'] = $strip($this->fields);
        if ($this->xpath && !Select::isXPath($this->baseSelector)) {
            $data['type'] = 'xpath';
        }
        if ($this->absoluteUrls) {
            $data['absoluteUrls'] = true;
        }
        return $data;
    }

    public function toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return json_encode($this->toArray(), $flags | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** PHP source for readonly DTO(s) carrying the equivalent #[Css]/#[XPath]/#[Regex] attributes. */
    public function toPhpClass(string $className): string
    {
        return (new SchemaClassWriter())->write($this, $className);
    }

    // ---- extraction ----------------------------------------------------

    /**
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function item(Node $element, array $fields, string $baseUrl): array
    {
        $item = [];
        foreach ($fields as $field) {
            $value = $field['type'] === 'computed'
                ? $this->computed($item, $field)
                : $this->guard($field, fn () => $this->field($element, $field, $baseUrl));
            if ($value !== null) {
                $item[self::name($field)] = $value;
            }
        }
        return $item;
    }

    /** @param array<string, mixed> $field */
    private function field(Node $element, array $field, string $baseUrl): mixed
    {
        if (isset($field['source'])) {
            $element = Select::nextSibling($element, is_scalar($field['source']) ? (string) $field['source'] : '');
            if ($element === null) {
                return $field['default'] ?? null;
            }
        }
        switch ($field['type']) {
            case 'nested':
                $target = is_string($field['selector'] ?? null) ? Select::first($element, $field['selector'], $this->xpath) : $element;
                return $target === null ? ($field['default'] ?? null) : $this->item($target, self::subFields($field), $baseUrl);
            case 'list':
            case 'nested_list':
                $targets = is_string($field['selector'] ?? null) ? Select::all($element, $field['selector'], $this->xpath) : [$element];
                $items = [];
                foreach ($targets as $target) {
                    $sub = $this->item($target, self::subFields($field), $baseUrl);
                    if ($sub !== []) {
                        $items[] = $sub;
                    }
                }
                return $items;
            default:
                return $this->single($element, $field, $baseUrl);
        }
    }

    /** @param array<string, mixed> $field */
    private function single(Node $element, array $field, string $baseUrl): mixed
    {
        $value = $element;
        if (is_string($field['selector'] ?? null)) {
            $value = Select::first($element, $field['selector'], $this->xpath);
            if ($value === null) {
                return $field['default'] ?? null;
            }
        }
        $attribute = $field['attribute'] ?? '';
        $attribute = is_scalar($attribute) ? (string) $attribute : '';
        $pattern = $field['pattern'] ?? '';
        $pattern = is_scalar($pattern) ? (string) $pattern : '';
        $group = $field['group'] ?? 1;
        $group = is_int($group) || is_string($group) ? $group : 1;
        foreach ((array) $field['type'] as $step) {
            $value = match ($step) {
                'text' => $value instanceof Node ? Select::text($value) : $value,
                'html' => $value instanceof Node ? Select::html($value) : $value,
                'attribute' => $value instanceof Element ? $this->attribute($value, $attribute, $baseUrl) : null,
                'regex' => $pattern !== ''
                    ? self::regex($pattern, $value instanceof Node ? Select::text($value) : $value, $group)
                    : $value,
                default => $value,
            };
            if ($value === null) {
                break;
            }
        }
        if ($value instanceof Node) {
            $value = Select::text($value);
        }
        if ($value !== null && isset($field['transform'])) {
            foreach ((array) $field['transform'] as $transform) {
                $value = self::transform($value, is_scalar($transform) ? (string) $transform : '');
            }
        }
        return $value ?? ($field['default'] ?? null);
    }

    private function attribute(Element $element, string $name, string $baseUrl): ?string
    {
        $value = $element->getAttribute($name);
        if ($value === null) {
            return null;
        }
        if ($this->absoluteUrls && isset(self::URL_ATTRS[strtolower($name)]) && $baseUrl !== '' && trim($value) !== '') {
            return Url::resolve($baseUrl, $name === 'srcset' ? trim(explode(' ', trim($value))[0]) : trim($value));
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $field
     */
    private function computed(array $item, array $field): mixed
    {
        // crawl4ai disables "expression" (eval); only callables are supported
        if (isset($field['function']) && is_callable($field['function'])) {
            try {
                return ($field['function'])($item);
            } catch (\Throwable) {
            }
        }
        return $field['default'] ?? null;
    }

    /** @param array<string, mixed> $field */
    private static function name(array $field): string
    {
        return is_scalar($field['name'] ?? null) ? (string) $field['name'] : '';
    }

    /**
     * @param array<string, mixed> $field
     * @return list<array<string, mixed>>
     */
    private static function subFields(array $field): array
    {
        $out = [];
        foreach (is_array($field['fields'] ?? null) ? $field['fields'] : [] as $sub) {
            if (is_array($sub)) {
                $out[] = self::stringKeyed($sub);
            }
        }
        return $out;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $field */
    private function guard(array $field, \Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return $field['default'] ?? null;
        }
    }

    /** Python-style regex search; returns the group (falls back to the whole match). */
    public static function regex(string $pattern, string $subject, int|string $group = 1): ?string
    {
        static $compiled = [];
        $pcre = $compiled[$pattern] ??= self::pcre($pattern);
        if (count($compiled) > 512) {
            $compiled = [$pattern => $pcre];
        }
        if (!@preg_match($pcre, $subject, $m)) {
            return null;
        }
        $value = $m[$group] ?? $m[0];
        return $value === '' && !isset($m[$group]) ? null : $value;
    }

    /** Python `re` pattern to PCRE: delimiters, UTF-8, inline flags preserved. */
    public static function pcre(string $pattern): string
    {
        return '~' . preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern) . '~u';
    }

    private static function transform(mixed $value, string $transform): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        return match (strtolower($transform)) {
            'lowercase', 'lower' => mb_strtolower($value),
            'uppercase', 'upper' => mb_strtoupper($value),
            'strip', 'trim' => trim($value),
            default => $value,
        };
    }

    /**
     * @param mixed $fields
     * @return list<array<string, mixed>>
     */
    private static function normalizeFields(mixed $fields, string $where): array
    {
        if (!is_array($fields)) {
            throw new \InvalidArgumentException("Schema \"$where\" must be a list");
        }
        $out = [];
        foreach (array_values($fields) as $i => $field) {
            if (!is_array($field) || !isset($field['name']) || !is_string($field['name']) || $field['name'] === '') {
                throw new \InvalidArgumentException("Schema $where[$i] needs a \"name\"");
            }
            $type = $field['type'] ?? 'text';
            $steps = is_array($type) ? array_values($type) : [$type];
            foreach ($steps as $step) {
                if (!is_string($step) || !in_array($step, self::TYPES, true)) {
                    throw new \InvalidArgumentException(sprintf('Schema field "%s": unknown type %s', $field['name'], json_encode($step)));
                }
            }
            $field['type'] = is_array($type) ? $steps : $type;
            if (in_array($field['type'], ['nested', 'list', 'nested_list'], true)) {
                $field['fields'] = self::normalizeFields($field['fields'] ?? [], $where . '.' . $field['name']);
            }
            if (in_array('attribute', $steps, true) && !isset($field['attribute'])) {
                throw new \InvalidArgumentException(sprintf('Schema field "%s": type "attribute" needs "attribute"', $field['name']));
            }
            if (isset($field['selector']) && !is_string($field['selector'])) {
                throw new \InvalidArgumentException(sprintf('Schema field "%s": "selector" must be a string', $field['name']));
            }
            $out[] = $field;
        }
        return $out;
    }
}
