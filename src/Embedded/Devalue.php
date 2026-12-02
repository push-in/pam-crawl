<?php

declare(strict_types=1);

namespace Pam\Crawl\Embedded;

/** Revives Nuxt 3 `__NUXT_DATA__` payloads (devalue flat-array format) into plain PHP arrays. */
final class Devalue
{
    /** @param mixed $flat a decoded payload; anything but a non-empty list is returned unchanged */
    public static function revive(mixed $flat): mixed
    {
        if (!is_array($flat) || !array_is_list($flat) || $flat === []) {
            return $flat;
        }
        $memo = [];
        return self::hydrate($flat, 0, $memo, 0);
    }

    /**
     * @param list<mixed> $flat
     * @param array<int, mixed> $memo
     */
    private static function hydrate(array $flat, int $index, array &$memo, int $depth): mixed
    {
        if ($index < 0) {
            return match ($index) { -3 => NAN, -4 => INF, -5 => -INF, -6 => -0.0, default => null };
        }
        if (array_key_exists($index, $memo)) {
            return $memo[$index];
        }
        if ($depth > 64 || !array_key_exists($index, $flat)) {
            return null;
        }
        $value = $flat[$index];
        if (!is_array($value)) {
            return $memo[$index] = $value;
        }
        $memo[$index] = null; // cycle guard
        if (array_is_list($value)) {
            if ($value !== [] && is_string($value[0])) {
                $tag = $value[0];
                $result = match ($tag) {
                    'Date' => $value[1] ?? null,
                    'Set' => array_map(fn ($i) => is_int($i) ? self::hydrate($flat, $i, $memo, $depth + 1) : $i, array_slice($value, 1)),
                    'Map' => self::map($flat, array_slice($value, 1), $memo, $depth),
                    'RegExp' => $value[1] ?? null,
                    'BigInt' => $value[1] ?? null,
                    'null' => null,
                    default => isset($value[1]) && is_int($value[1]) && count($value) === 2
                        ? self::hydrate($flat, $value[1], $memo, $depth + 1) // Reactive, Ref, ShallowReactive, EmptyRef...
                        : $value,
                };
                return $memo[$index] = $result;
            }
            $result = [];
            foreach ($value as $i) {
                $result[] = is_int($i) ? self::hydrate($flat, $i, $memo, $depth + 1) : $i;
            }
            return $memo[$index] = $result;
        }
        $result = [];
        foreach ($value as $key => $i) {
            $result[$key] = is_int($i) ? self::hydrate($flat, $i, $memo, $depth + 1) : $i;
        }
        return $memo[$index] = $result;
    }

    /**
     * @param list<mixed> $flat
     * @param list<mixed> $pairs
     * @param array<int, mixed> $memo
     * @return array<string, mixed>
     */
    private static function map(array $flat, array $pairs, array &$memo, int $depth): array
    {
        $out = [];
        for ($i = 0; $i + 1 < count($pairs); $i += 2) {
            $key = is_int($pairs[$i]) ? self::hydrate($flat, $pairs[$i], $memo, $depth + 1) : $pairs[$i];
            $out[is_scalar($key) ? (string) $key : (string) $i] = is_int($pairs[$i + 1]) ? self::hydrate($flat, $pairs[$i + 1], $memo, $depth + 1) : $pairs[$i + 1];
        }
        return $out;
    }
}
