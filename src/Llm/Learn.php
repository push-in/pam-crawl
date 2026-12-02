<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Pam\Crawl\Extract\Css;
use Pam\Crawl\Extract\Item;
use Pam\Crawl\Extract\Lower;
use Pam\Crawl\Extract\Regex;
use Pam\Crawl\Extract\Schema;
use Pam\Crawl\Extract\Trim;
use Pam\Crawl\Extract\Upper;
use Pam\Crawl\Extract\XPath;
use Pam\Crawl\Page;

/**
 * "Learn once" extraction: for a DTO without selectors (or with only some), the LLM writes
 * the selectors once per site layout; afterwards extraction runs on plain CSS/XPath with
 * no LLM call. Fields that already carry #[Css]/#[XPath]/#[Regex] keep their selectors.
 *
 *   final readonly class Product { public function __construct(public string $name, public ?float $price = null, public ?string $url = null) {} }
 *   $products = Learn::extract($page, Product::class, new Config('openai/gpt-4o-mini'), '/var/cache/pam-learn');
 *
 * Learned schemas are cached in memory (bounded) and, with a cache dir, on disk, keyed by
 * (domain, DTO shape, layout hash). A cached schema that stops matching is relearned once.
 */
final class Learn
{
    private const int MEMORY = 256;
    /** @var array<string, Schema> */
    private static array $memory = [];

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return list<T>
     */
    public static function extract(Page $page, string $dtoClass, Config|Client $llm, ?string $cacheDir = null, ?string $query = null): array
    {
        $schema = self::schema($page, $dtoClass, $llm, $cacheDir, $query);
        $objects = self::hydrate($schema, $page, $dtoClass);
        if ($objects === [] && self::$lastWasCached) {
            // layout drift: relearn once and overwrite the cache entry
            $schema = self::schema($page, $dtoClass, $llm, $cacheDir, $query, refresh: true);
            $objects = self::hydrate($schema, $page, $dtoClass);
        }
        return $objects;
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T|null
     */
    public static function one(Page $page, string $dtoClass, Config|Client $llm, ?string $cacheDir = null, ?string $query = null): ?object
    {
        return self::extract($page, $dtoClass, $llm, $cacheDir, $query)[0] ?? null;
    }

    /**
     * The learned (cached) schema for this page layout and DTO.
     * @param class-string $dtoClass
     */
    public static function schema(Page $page, string $dtoClass, Config|Client $llm, ?string $cacheDir = null, ?string $query = null, bool $refresh = false): Schema
    {
        $members = Dto::members($dtoClass);
        $item = (new \ReflectionClass($dtoClass))->getAttributes(Item::class)[0] ?? null;
        $itemSelector = $item?->newInstance()->selector;
        $known = self::knownFields($members);
        $host = strtolower((string) parse_url($page->finalUrl, PHP_URL_HOST));
        $shape = hash('xxh128', Json::encode([$dtoClass, array_map(static fn ($m) => [$m['name'], $m['type'], $m['nullable']], $members), $itemSelector, $known, $query], false));
        $key = hash('xxh128', $host . "\0" . $shape . "\0" . Structure::hash($page->document));
        $file = $cacheDir !== null ? rtrim($cacheDir, '/') . '/learn-' . $key . '.json' : null;

        self::$lastWasCached = false;
        if (!$refresh) {
            if (isset(self::$memory[$key])) {
                self::$lastWasCached = true;
                return self::$memory[$key];
            }
            if ($file !== null && is_file($file)) {
                try {
                    self::$lastWasCached = true;
                    return self::remember($key, Schema::fromJson((string) file_get_contents($file)));
                } catch (\Throwable) {
                    self::$lastWasCached = false;
                }
            }
        }

        $example = [];
        $expected = [];
        $describe = [];
        foreach ($members as $m) {
            $example[$m['name']] = self::sample($m);
            if (!$m['nullable'] && !$m['optional']) {
                $expected[] = $m['name'];
            }
            $describe[] = '- ' . $m['name'] . ' (' . ($m['each'] !== null ? 'list' : ($m['class'] !== null ? 'object' : $m['type']))
                . ($m['nullable'] || $m['optional'] ? ', optional' : ', required')
                . (isset($known[$m['name']]['selector']) ? ', already known: selector "' . Value::str($known[$m['name']]['selector']) . '"' : '') . ')';
        }
        $short = substr((string) strrchr('\\' . $dtoClass, '\\'), 1);
        $prompt = ($query !== null && $query !== '' ? $query . "\n\n" : '')
            . "Extract $short " . ($itemSelector !== null ? "items (each item is matched by baseSelector \"$itemSelector\" — use exactly that baseSelector)" : 'data')
            . ". Use these exact field names:\n" . implode("\n", $describe)
            . "\nPrefer \"attribute\" fields for URLs (href/src) and keep numbers as text (no regex needed).";
        $generator = new SchemaGenerator($llm);
        $schema = $generator->generate($page, $prompt, $example, 'css', true, 3, $page->finalUrl, $expected !== [] ? $expected : null);
        $schema = self::merge($schema, $known, $itemSelector);
        if ($file !== null) {
            $dir = dirname($file);
            if (is_dir($dir) || @mkdir($dir, 0o775, true) || is_dir($dir)) {
                $tmp = $file . '.' . getmypid() . '.tmp';
                if (@file_put_contents($tmp, $schema->toJson()) !== false) {
                    @rename($tmp, $file);
                }
            }
        }
        return self::remember($key, $schema);
    }

    private static bool $lastWasCached = false;

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return list<T>
     */
    private static function hydrate(Schema $schema, Page $page, string $dtoClass): array
    {
        $out = [];
        foreach ($schema->extract($page) as $row) {
            $object = Dto::hydrate($dtoClass, $row);
            if ($object !== null) {
                $out[] = $object;
            }
        }
        return $out;
    }

    /**
     * Schema fields for DTO members that already declare selectors.
     * @param list<array{name: string, attributes: list<object>}> $members
     * @return array<string, array<string, mixed>>
     */
    private static function knownFields(array $members): array
    {
        $known = [];
        foreach ($members as $m) {
            $field = null;
            $transforms = [];
            $regex = null;
            foreach ($m['attributes'] as $attr) {
                if ($field === null && $attr instanceof Css) {
                    $field = ['name' => $m['name'], 'selector' => $attr->selector, 'type' => $attr->attr !== null ? 'attribute' : ($attr->html ? 'html' : 'text')];
                    if ($attr->attr !== null) {
                        $field['attribute'] = $attr->attr;
                    }
                } elseif ($field === null && $attr instanceof XPath) {
                    $field = ['name' => $m['name'], 'selector' => $attr->expression, 'type' => $attr->attr !== null ? 'attribute' : 'text'];
                    if ($attr->attr !== null) {
                        $field['attribute'] = $attr->attr;
                    }
                } elseif ($attr instanceof Regex) {
                    $regex = $attr;
                } elseif ($attr instanceof Lower || $attr instanceof Upper || $attr instanceof Trim) {
                    $transforms[] = match (true) {
                        $attr instanceof Lower => 'lowercase',
                        $attr instanceof Upper => 'uppercase',
                        default => 'strip',
                    };
                }
            }
            if ($regex !== null) {
                $field ??= ['name' => $m['name'], 'type' => 'text'];
                $field['type'] = [...(array) $field['type'], 'regex'];
                $field['pattern'] = self::stripDelimiters($regex->pattern);
                $field['group'] = $regex->group;
            }
            if ($field !== null) {
                if ($transforms !== []) {
                    $field['transform'] = count($transforms) === 1 ? $transforms[0] : $transforms;
                }
                $known[$m['name']] = $field;
            }
        }
        return $known;
    }

    /** @param array<string, array<string, mixed>> $known */
    private static function merge(Schema $schema, array $known, ?string $itemSelector): Schema
    {
        if ($known === [] && $itemSelector === null) {
            return $schema;
        }
        $data = $schema->toArray();
        if ($itemSelector !== null) {
            $data['baseSelector'] = $itemSelector;
        }
        $fields = [];
        foreach (Value::arr($data['fields'] ?? []) as $field) {
            $name = is_array($field) ? Value::str($field['name'] ?? null) : '';
            $fields[$name] = $known[$name] ?? $field;
        }
        foreach ($known as $name => $field) {
            $fields[$name] ??= $field;
        }
        $data['fields'] = array_values($fields);
        return Schema::fromArray($data);
    }

    /** @param array{type: string, class: ?class-string, each: ?class-string} $m */
    private static function sample(array $m): mixed
    {
        if ($m['class'] !== null) {
            return array_map(self::sample(...), array_column(Dto::members($m['class']), null, 'name'));
        }
        if ($m['each'] !== null) {
            return [array_map(self::sample(...), array_column(Dto::members($m['each']), null, 'name'))];
        }
        return match ($m['type']) {
            'int' => 42,
            'float' => 19.99,
            'bool' => true,
            'array' => ['...'],
            default => '...',
        };
    }

    private static function stripDelimiters(string $pattern): string
    {
        if (preg_match('/^([~#\/!@%|])(.*)\1([a-zA-Z]*)$/s', $pattern, $m) && @preg_match($pattern, '') !== false) {
            return ($m[3] !== '' && str_contains($m[3], 'i') ? '(?i)' : '') . $m[2];
        }
        return $pattern;
    }

    private static function remember(string $key, Schema $schema): Schema
    {
        if (count(self::$memory) >= self::MEMORY) {
            array_shift(self::$memory);
        }
        return self::$memory[$key] = $schema;
    }
}
