<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/**
 * Dot-path lookup: "props.pageProps.items.0.name", "*" for any key,
 * and a leading ".." to search the key anywhere ("..price").
 */
final class Path
{
    public static function get(mixed $data, string $path): mixed
    {
        if (str_starts_with($path, '..')) {
            $rest = explode('.', substr($path, 2));
            $key = array_shift($rest);
            $found = self::find($data, (string) $key, 0);
            return $found === null || $rest === [] ? $found : self::get($found, implode('.', $rest));
        }
        $segments = $path === '' ? [] : explode('.', $path);
        return self::walk($data, $segments);
    }

    /** @param list<string> $segments */
    private static function walk(mixed $data, array $segments): mixed
    {
        if ($segments === []) {
            return $data;
        }
        $key = array_shift($segments);
        if (!is_array($data)) {
            return null;
        }
        if ($key === '*') {
            foreach ($data as $value) {
                $found = self::walk($value, $segments);
                if ($found !== null) {
                    return $found;
                }
            }
            return null;
        }
        if (array_key_exists($key, $data)) {
            return self::walk($data[$key], $segments);
        }
        // JSON-LD values are often a list of one: let "offers.price" pass through it
        if (array_is_list($data) && isset($data[0]) && is_array($data[0])) {
            return self::walk($data[0], [$key, ...$segments]);
        }
        return null;
    }

    private static function find(mixed $data, string $key, int $depth): mixed
    {
        if (!is_array($data) || $depth > 40) {
            return null;
        }
        if (array_key_exists($key, $data) && $data[$key] !== null) {
            return $data[$key];
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $found = self::find($value, $key, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }
}
