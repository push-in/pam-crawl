<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Dom\Attr;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Html\XPath as X;
use Pam\Crawl\Page;

/**
 * Hydrates typed PHP objects from a page using property attributes.
 * Several sources on one property form a fallback chain:
 *   #[Css('.price'), JsonLd('offers.price', type: 'Product'), Money] public int $priceCents
 * Plans are compiled once per class and kept for the life of the PAM worker.
 */
final class Extractor
{
    /** @var array<class-string, self> */
    private static array $plans = [];

    /**
     * @param class-string $class
     * @param list<Field> $fields
     */
    private function __construct(
        public readonly string $class,
        private readonly array $fields,
        private readonly ?string $itemSelector,
        private readonly bool $constructor,
    ) {
    }

    /** @param class-string $class */
    public static function for(string $class): self
    {
        return self::$plans[$class] ??= self::compile($class);
    }

    public function one(Page $page): ?object
    {
        try {
            return $this->build(new Context($page, $page->document, $page->baseUrl));
        } catch (ExtractionFailed) {
            return null;
        }
    }

    public function oneOrFail(Page $page): object
    {
        return $this->build(new Context($page, $page->document, $page->baseUrl));
    }

    /** @return list<object> */
    public function all(Page $page, ?string $each = null): array
    {
        $selector = $each ?? $this->itemSelector;
        if ($selector === null) {
            $one = $this->one($page);
            return $one === null ? [] : [$one];
        }
        $ctx = new Context($page, $page->document, $page->baseUrl);
        $out = [];
        foreach (X::select($page->document, $selector) as $element) {
            try {
                $out[] = $this->build($ctx->at($element));
            } catch (ExtractionFailed) {
                // incomplete card: skip, like crawl4ai skips empty items
            }
        }
        return $out;
    }

    public function build(Context $ctx): object
    {
        $values = [];
        foreach ($this->fields as $field) {
            $value = $this->resolve($field, $ctx);
            if ($value === null) {
                if ($field->hasDefault) {
                    continue;
                }
                if (!$field->nullable) {
                    throw new ExtractionFailed($this->class, $field->name, 'no value found');
                }
            }
            $values[$field->name] = $value;
        }
        if ($this->constructor) {
            return new ($this->class)(...$values);
        }
        $object = new ($this->class)();
        foreach ($values as $name => $value) {
            $object->{$name} = $value;
        }
        return $object;
    }

    private function resolve(Field $field, Context $ctx): mixed
    {
        $wantsList = $field->type === 'array' || $field->eachClass !== null;
        $value = null;
        $sources = $field->sources;

        if ($sources === [] && $field->objectClass !== null) {
            return self::nested($field->objectClass, $ctx);
        }
        // a lone Regex is a source over the scope's text; after another source it is a transform
        $transforms = $field->transforms;
        foreach ($sources as $i => $source) {
            if ($source instanceof Regex && $i > 0) {
                continue;
            }
            $value = $this->read($source, $field, $ctx, $wantsList);
            if ($value !== null && $value !== [] && $value !== '') {
                break;
            }
            $value = null;
        }
        if ($value === null) {
            return null;
        }
        foreach ($sources as $i => $source) {
            if ($source instanceof Regex && $i > 0) {
                $value = $source->apply($value, $ctx);
            }
        }
        foreach ($transforms as $transform) {
            $value = $transform->apply($value, $ctx);
        }
        return $value === null ? null : self::cast($value, $field);
    }

    private function read(Source $source, Field $field, Context $ctx, bool $wantsList): mixed
    {
        switch (true) {
            case $source instanceof Css:
            case $source instanceof XPath:
                $selector = $source instanceof Css ? $source->selector : $source->expression;
                $attr = $source->attr;
                $all = $wantsList || $source->all;
                if ($source instanceof XPath || X::isXPath($selector)) {
                    $nodes = X::query($ctx->node, $selector);
                    if ($nodes === []) {
                        $scalar = @X::evaluate($ctx->node, $selector);
                        return is_scalar($scalar) && $scalar !== '' ? $scalar : null;
                    }
                } else {
                    $nodes = self::css($ctx->node, $selector, $all);
                }
                if ($nodes === []) {
                    return null;
                }
                if ($field->eachClass !== null) {
                    $items = [];
                    $plan = self::for($field->eachClass);
                    foreach ($nodes as $node) {
                        try {
                            $items[] = $plan->build($ctx->at($node));
                        } catch (ExtractionFailed) {
                        }
                    }
                    return $items;
                }
                if ($field->objectClass !== null) {
                    return self::nested($field->objectClass, $ctx->at($nodes[0]));
                }
                $html = $source instanceof Css && $source->html;
                $values = array_map(fn (Node $n) => $this->nodeValue($n, $attr, $html, $ctx), $all ? $nodes : [$nodes[0]]);
                $values = array_values(array_filter($values, static fn ($v) => $v !== null && $v !== ''));
                return $all ? $values : ($values[0] ?? null);
            case $source instanceof JsonLd:
                foreach ($ctx->page->jsonLd as $node) {
                    if ($source->type !== null && !self::isType($node, $source->type)) {
                        continue;
                    }
                    $value = Path::get($node, $source->path);
                    if ($value !== null) {
                        return $value;
                    }
                }
                return null;
            case $source instanceof Embedded:
                return Path::get($ctx->page->embedded, $source->path);
            case $source instanceof Meta:
                $meta = $ctx->page->meta;
                $name = $source->name;
                if (property_exists($meta, $name) && is_string($meta->{$name}) && $meta->{$name} !== '') {
                    return $meta->{$name};
                }
                return $meta->all[strtolower($name)] ?? null;
            case $source instanceof PageValue:
                return match ($source->name) {
                    'url' => $ctx->page->url,
                    'finalUrl', 'final_url' => $ctx->page->finalUrl,
                    'status' => $ctx->page->status,
                    'title' => $ctx->page->meta->title,
                    default => null,
                };
            case $source instanceof Regex:
                return $source->apply(X::text($ctx->node instanceof HTMLDocument ? ($ctx->node->body ?? $ctx->node) : $ctx->node), $ctx);
        }
        return null;
    }

    private function nodeValue(Node $node, ?string $attr, bool $html, Context $ctx): mixed
    {
        if ($node instanceof Attr) {
            return self::absolutize($node->localName, trim($node->value), $ctx);
        }
        if ($node instanceof Text) {
            return trim($node->data);
        }
        if (!$node instanceof Element) {
            return null;
        }
        if ($attr !== null) {
            $value = $node->getAttribute($attr);
            if (($attr === 'src' || $attr === 'data-src') && $node->localName === 'img') {
                $value = Url::imageSource($node) ?? $value;
            }
            return $value === null ? null : self::absolutize($attr, trim($value), $ctx);
        }
        if ($html) {
            return $node->innerHTML;
        }
        if ($node->localName === 'meta') {
            return trim((string) $node->getAttribute('content'));
        }
        if (in_array($node->localName, ['input', 'option'], true) && $node->hasAttribute('value')) {
            return trim((string) $node->getAttribute('value'));
        }
        return X::text($node);
    }

    private static function absolutize(string $attr, string $value, Context $ctx): string
    {
        return in_array($attr, ['href', 'src', 'data-src', 'srcset', 'action', 'poster', 'content'], true)
            && $value !== '' && ($attr !== 'content' || preg_match('#^(/|https?://)#', $value))
            ? Url::resolve($ctx->baseUrl, $attr === 'srcset' ? trim(explode(' ', $value)[0]) : $value)
            : $value;
    }

    /** @return list<Node> */
    private static function css(Node $node, string $selector, bool $all): array
    {
        if (!$node instanceof Element && !$node instanceof HTMLDocument) {
            return [];
        }
        // ":scope" lets item selectors match the context element itself
        if ($node instanceof Element && $selector === ':scope') {
            return [$node];
        }
        if (!$all) {
            $one = $node->querySelector($selector);
            return $one === null ? [] : [$one];
        }
        return iterator_to_array($node->querySelectorAll($selector), false);
    }

    /** @param class-string $class */
    private static function nested(string $class, Context $ctx): ?object
    {
        try {
            return self::for($class)->build($ctx);
        } catch (ExtractionFailed) {
            return null;
        }
    }

    /** @param array<string, mixed> $node */
    private static function isType(array $node, string $type): bool
    {
        $types = (array) ($node['@type'] ?? []);
        foreach ($types as $t) {
            if (is_string($t) && strcasecmp($t, $type) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }

    private static function cast(mixed $value, Field $field): mixed
    {
        return match ($field->type) {
            'int' => is_array($value) ? null : (is_int($value) ? $value : (($n = Number::parse(self::text($value))) === null ? null : (int) round($n))),
            'float' => is_array($value) ? null : (is_float($value) || is_int($value) ? (float) $value : Number::parse(self::text($value))),
            'bool' => is_bool($value) ? $value : (bool) preg_match('/^(1|true|yes|sim|on|instock|in stock|available|disponivel|disponível|https?:\/\/schema\.org\/instock)$/i', trim(self::text(is_array($value) ? ($value[0] ?? '') : $value))),
            'string' => is_array($value) ? (is_scalar($value[0] ?? null) ? (string) $value[0] : json_encode($value)) : (is_scalar($value) ? (string) $value : json_encode($value)),
            'array' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }

    /** @param class-string $class */
    private static function compile(string $class): self
    {
        $ref = new \ReflectionClass($class);
        $item = $ref->getAttributes(Item::class)[0] ?? null;
        $ctor = $ref->getConstructor();
        $members = $ctor !== null && $ctor->getNumberOfParameters() > 0
            ? $ctor->getParameters()
            : array_values(array_filter($ref->getProperties(\ReflectionProperty::IS_PUBLIC), static fn ($p) => !$p->isStatic()));
        $fields = [];
        foreach ($members as $member) {
            $type = $member->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';
            $sources = [];
            $transforms = [];
            $each = null;
            foreach ($member->getAttributes() as $attribute) {
                if (!class_exists($attribute->getName())) {
                    continue;
                }
                $instance = $attribute->newInstance();
                if ($instance instanceof Each) {
                    $each = $instance->class;
                    continue;
                }
                if ($instance instanceof Source) {
                    $sources[] = $instance;
                } elseif ($instance instanceof Transform) {
                    $transforms[] = $instance;
                }
            }
            $hasDefault = $member instanceof \ReflectionParameter ? $member->isDefaultValueAvailable() : $member->hasDefaultValue();
            $objectClass = $type instanceof \ReflectionNamedType && !$type->isBuiltin() && class_exists($typeName) ? $typeName : null;
            $fields[] = new Field(
                name: $member->getName(),
                type: $typeName,
                nullable: $type === null || $type->allowsNull(),
                hasDefault: $hasDefault,
                default: $hasDefault ? ($member instanceof \ReflectionParameter ? $member->getDefaultValue() : $member->getDefaultValue()) : null,
                sources: $sources,
                transforms: $transforms,
                objectClass: $objectClass,
                eachClass: $each,
            );
        }
        return new self($class, $fields, $item?->newInstance()->selector, $ctor !== null && $ctor->getNumberOfParameters() > 0);
    }
}
