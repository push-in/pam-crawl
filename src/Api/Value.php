<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

/** Lenient scalar coercion for values coming from JSON, YAML, env and "k=v" CLI strings. */
final class Value
{
    public static function bool(mixed $v): bool
    {
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on', 'y'], true);
        }
        return (bool) $v;
    }

    public static function int(mixed $v, string $name = 'value'): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            return (int) $v;
        }
        throw new \InvalidArgumentException("{$name} must be an integer.");
    }

    public static function float(mixed $v, string $name = 'value'): float
    {
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            return (float) $v;
        }
        throw new \InvalidArgumentException("{$name} must be a number.");
    }

    public static function string(mixed $v, string $name = 'value'): string
    {
        if (is_string($v) || is_int($v) || is_float($v)) {
            return (string) $v;
        }
        throw new \InvalidArgumentException("{$name} must be a string.");
    }

    /** Best-effort string for loose input: scalars and Stringable as-is, anything else ''. */
    public static function text(mixed $v): string
    {
        return is_scalar($v) || $v instanceof \Stringable ? (string) $v : '';
    }

    /** Best-effort int for loose input (like an (int) cast); non-scalars give 0. */
    public static function toInt(mixed $v): int
    {
        return is_scalar($v) ? (int) $v : 0;
    }

    /**
     * Re-types a decoded object (JSON/YAML) as string-keyed; keys are kept as they are.
     * @param array<mixed> $v
     * @return array<string, mixed>
     */
    public static function assoc(array $v): array
    {
        $out = [];
        foreach ($v as $k => $item) {
            $out[(string) $k] = $item;
        }
        return $out;
    }

    /** @return list<string> from a list or a comma-separated string */
    public static function strings(mixed $v, string $name = 'value'): array
    {
        if (is_string($v)) {
            return array_values(array_filter(array_map(trim(...), explode(',', $v)), static fn (string $s): bool => $s !== ''));
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $item) {
                $out[] = self::string($item, $name);
            }
            return $out;
        }
        throw new \InvalidArgumentException("{$name} must be a list of strings.");
    }

    /** @return array<string, string> from an object, a list of {name,value}, or "a:b;c:d" */
    public static function map(mixed $v, string $name = 'value'): array
    {
        if (is_string($v)) {
            $out = [];
            foreach (preg_split('/[;\n]/', $v) ?: [] as $pair) {
                [$k, $val] = array_pad(preg_split('/[:=]/', $pair, 2) ?: [], 2, '');
                if (trim($k) !== '') {
                    $out[trim($k)] = trim($val);
                }
            }
            return $out;
        }
        if (!is_array($v)) {
            throw new \InvalidArgumentException("{$name} must be an object.");
        }
        $out = [];
        foreach ($v as $k => $val) {
            if (is_array($val) && isset($val['name'])) {
                $out[self::text($val['name'])] = self::text($val['value'] ?? '');
            } elseif (is_scalar($val)) {
                $out[(string) $k] = (string) $val;
            }
        }
        return $out;
    }

    /** Parses a CLI scalar: true/false/null/int/float/JSON, else the raw string. */
    public static function parse(string $raw): mixed
    {
        $t = trim($raw);
        return match (true) {
            in_array(strtolower($t), ['true', 'yes', 'on'], true) => true,
            in_array(strtolower($t), ['false', 'no', 'off'], true) => false,
            strtolower($t) === 'null' => null,
            preg_match('/^-?\d+$/', $t) === 1 => (int) $t,
            is_numeric($t) => (float) $t,
            $t !== '' && ($t[0] === '[' || $t[0] === '{') && json_validate($t) => json_decode($t, true),
            default => $t,
        };
    }

    /**
     * "k=v,k2=v2" (crwl -c/-b). Commas inside [...] / {...} / quotes are kept.
     * @return array<string, mixed>
     */
    public static function keyValues(string $spec): array
    {
        $out = [];
        $depth = 0;
        $quote = null;
        $buf = '';
        $pairs = [];
        $len = strlen($spec);
        for ($i = 0; $i < $len; ++$i) {
            $c = $spec[$i];
            if ($quote !== null) {
                $quote = $c === $quote ? null : $quote;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '[' || $c === '{') {
                ++$depth;
            } elseif ($c === ']' || $c === '}') {
                --$depth;
            } elseif ($c === ',' && $depth === 0) {
                $pairs[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $pairs[] = $buf;
        foreach ($pairs as $pair) {
            if (trim($pair) === '') {
                continue;
            }
            if (!str_contains($pair, '=')) {
                throw new \InvalidArgumentException("Expected key=value, got \"{$pair}\".");
            }
            [$k, $v] = explode('=', $pair, 2);
            $v = trim($v);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $out[trim($k)] = substr($v, 1, -1);
            } else {
                $out[trim($k)] = self::parse($v);
            }
        }
        return $out;
    }
}
