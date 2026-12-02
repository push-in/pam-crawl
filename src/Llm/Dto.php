<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Pam\Crawl\Extract\Each;
use Pam\Crawl\Extract\Number;

/**
 * PHP DTO <-> JSON bridge for LLM structured output: derives a JSON Schema from a
 * class's constructor (or public properties) and hydrates decoded JSON back into
 * instances. Keys match the parameter name or its snake_case form.
 */
final class Dto
{
    /** @var array<class-string, list<array{name: string, type: string, nullable: bool, optional: bool, default: mixed, class: ?class-string, each: ?class-string, attributes: list<object>}>> */
    private static array $members = [];

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    public static function schema(string $class, int $depth = 0): array
    {
        $properties = [];
        $required = [];
        foreach (self::members($class) as $m) {
            $prop = match (true) {
                $m['class'] !== null && $depth < 4 => self::schema($m['class'], $depth + 1),
                $m['each'] !== null && $depth < 4 => ['type' => 'array', 'items' => self::schema($m['each'], $depth + 1)],
                default => self::scalar($m['type']),
            };
            if ($m['nullable'] && isset($prop['type']) && is_string($prop['type'])) {
                $prop['type'] = [$prop['type'], 'null'];
            }
            $properties[$m['name']] = $prop;
            if (!$m['optional'] && !$m['nullable']) {
                $required[] = $m['name'];
            }
        }
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        $schema = ['title' => $short, 'type' => 'object', 'properties' => $properties ?: new \stdClass()];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<mixed> $data decoded JSON object (string keys expected)
     * @return T|null
     */
    public static function hydrate(string $class, array $data): ?object
    {
        $args = [];
        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        foreach (self::members($class) as $m) {
            $raw = self::lookup($data, $m['name']);
            $value = $raw === null ? null : self::cast($raw, $m);
            if ($value === null) {
                if ($m['optional']) {
                    continue;
                }
                if (!$m['nullable']) {
                    return null;
                }
            }
            $args[$m['name']] = $value;
        }
        try {
            if ($ctor !== null && $ctor->getNumberOfParameters() > 0) {
                return $ref->newInstanceArgs($args);
            }
            $object = $ref->newInstance();
            foreach ($args as $name => $value) {
                $object->{$name} = $value;
            }
            return $object;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param class-string $class
     * @return list<array{name: string, type: string, nullable: bool, optional: bool, default: mixed, class: ?class-string, each: ?class-string, attributes: list<object>}>
     */
    public static function members(string $class): array
    {
        if (isset(self::$members[$class])) {
            return self::$members[$class];
        }
        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        $list = $ctor !== null && $ctor->getNumberOfParameters() > 0
            ? $ctor->getParameters()
            : array_values(array_filter($ref->getProperties(\ReflectionProperty::IS_PUBLIC), static fn ($p) => !$p->isStatic()));
        $out = [];
        foreach ($list as $member) {
            $type = $member->getType();
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';
            $optional = $member instanceof \ReflectionParameter ? $member->isDefaultValueAvailable() : $member->hasDefaultValue();
            $attributes = [];
            $each = null;
            foreach ($member->getAttributes() as $attribute) {
                if (!class_exists($attribute->getName())) {
                    continue;
                }
                $instance = $attribute->newInstance();
                if ($instance instanceof Each) {
                    $each = $instance->class;
                }
                $attributes[] = $instance;
            }
            $out[] = [
                'name' => $member->getName(),
                'type' => $name,
                'nullable' => $type === null || $type->allowsNull(),
                'optional' => $optional,
                'default' => $optional ? ($member instanceof \ReflectionParameter ? $member->getDefaultValue() : $member->getDefaultValue()) : null,
                'class' => $type instanceof \ReflectionNamedType && !$type->isBuiltin() && class_exists($name) ? $name : null,
                'each' => $each,
                'attributes' => $attributes,
            ];
        }
        return self::$members[$class] = $out;
    }

    /** @return array<string, mixed> */
    private static function scalar(string $type): array
    {
        return match ($type) {
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'array', 'iterable' => ['type' => 'array', 'items' => ['type' => 'string']],
            'string' => ['type' => 'string'],
            default => [],
        };
    }

    /** @param array<mixed> $data */
    private static function lookup(array $data, string $name): mixed
    {
        if (array_key_exists($name, $data)) {
            return $data[$name];
        }
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        if (array_key_exists($snake, $data)) {
            return $data[$snake];
        }
        foreach ($data as $key => $value) {
            if (is_string($key) && strcasecmp(str_replace(['_', '-', ' '], '', $key), $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /** @param array{type: string, class: ?class-string, each: ?class-string} $m */
    private static function cast(mixed $value, array $m): mixed
    {
        if ($m['class'] !== null) {
            return is_array($value) ? self::hydrate($m['class'], $value) : null;
        }
        if ($m['each'] !== null) {
            if (!is_array($value)) {
                return null;
            }
            return array_values(array_filter(array_map(fn ($v) => is_array($v) ? self::hydrate($m['each'], $v) : null, $value)));
        }
        return match ($m['type']) {
            'int' => is_int($value) ? $value : (is_scalar($value) && ($n = Number::parse((string) $value)) !== null ? (int) round($n) : null),
            'float' => is_float($value) || is_int($value) ? (float) $value : (is_scalar($value) ? Number::parse((string) $value) : null),
            'bool' => is_bool($value) ? $value : (is_scalar($value) ? (bool) preg_match('/^(1|true|yes|y|sim|on)$/i', trim((string) $value)) : null),
            'string' => is_scalar($value) ? (string) $value : (is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : null),
            'array', 'iterable' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }
}
