<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/**
 * Narrowing helpers for decoded JSON (seed/adaptive caches and state files).
 * Scalars and null follow PHP's own casts; arrays and objects fall back to the default.
 *
 * @internal
 */
final class Data
{
    public static function str(mixed $value, string $default = ''): string
    {
        return is_scalar($value) || $value === null ? (string) $value : $default;
    }

    public static function float(mixed $value, float $default = 0.0): float
    {
        return is_scalar($value) || $value === null ? (float) $value : $default;
    }

    public static function int(mixed $value, int $default = 0): int
    {
        return is_scalar($value) || $value === null ? (int) $value : $default;
    }

    /** null stays null, scalars become strings, anything else null. */
    public static function strOrNull(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * String-keyed copy of an array (non-arrays become []); numeric keys stay numeric at runtime.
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

    /** @return list<mixed> values of an array (non-arrays become []) */
    public static function items(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        return array_map(static fn (mixed $v): string => self::str($v), self::items($value));
    }

    /** @return list<int> */
    public static function ints(mixed $value): array
    {
        return array_map(static fn (mixed $v): int => self::int($v), self::items($value));
    }

    /** @return array<string, int> */
    public static function intMap(mixed $value): array
    {
        return array_map(static fn (mixed $v): int => self::int($v), self::map($value));
    }
}
