<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * Narrowing helpers for untyped values (decoded JSON, option bags).
 *
 * Each helper mirrors PHP's own cast for scalars and null, and falls back to
 * the default for arrays and objects instead of producing "Array" or 1.
 *
 * @internal
 */
final class Value
{
    public static function str(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }
        return $value instanceof \Stringable ? (string) $value : $default;
    }

    public static function int(mixed $value, int $default = 0): int
    {
        return is_scalar($value) || $value === null ? (int) $value : $default;
    }

    public static function float(mixed $value, float $default = 0.0): float
    {
        return is_scalar($value) || $value === null ? (float) $value : $default;
    }

    /** Returns null for null, the string form for scalars, null otherwise. */
    public static function strOrNull(mixed $value): ?string
    {
        return $value === null ? null : (is_scalar($value) || $value instanceof \Stringable ? (string) $value : null);
    }

    /**
     * Same as an `(array)` cast for arrays and null; wraps scalars like `(array)` does.
     *
     * @return array<mixed>
     */
    public static function arr(mixed $value): array
    {
        return is_array($value) ? $value : ($value === null ? [] : [$value]);
    }

    /**
     * Copies an array as a string-keyed map (non-arrays become []). Numeric keys stay
     * numeric at runtime, exactly as in the source array.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        $out = [];
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $out[(string) $k] = $v;
            }
        }
        return $out;
    }

    /**
     * Walks nested arrays: Value::at($data, 'choices', 0, 'message').
     */
    public static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $v) {
            $out[] = self::str($v);
        }
        return $out;
    }
}
