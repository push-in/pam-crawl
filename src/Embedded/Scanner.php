<?php

declare(strict_types=1);

namespace Pam\Crawl\Embedded;

/** @internal Minimal JS lexer helpers: balanced {...}/[...] and string literals, string-aware. */
final class Scanner
{
    public static function balanced(string $code, int $start): ?string
    {
        $open = $code[$start] ?? '';
        if ($open !== '{' && $open !== '[') {
            return null;
        }
        $depth = 0;
        $length = strlen($code);
        for ($i = $start; $i < $length; ++$i) {
            $c = $code[$i];
            if ($c === '"' || $c === "'" || $c === '`') {
                $i = self::skipString($code, $i);
                if ($i < 0) {
                    return null;
                }
                continue;
            }
            if ($c === '{' || $c === '[') {
                ++$depth;
            } elseif ($c === '}' || $c === ']') {
                if (--$depth === 0) {
                    return substr($code, $start, $i - $start + 1);
                }
            }
        }
        return null;
    }

    /** Decoded value of the JS string literal starting at $start. */
    public static function stringLiteral(string $code, int $start): ?string
    {
        $end = self::skipString($code, $start);
        if ($end < 0) {
            return null;
        }
        $body = substr($code, $start + 1, $end - $start - 1);
        if ($code[$start] === "'") {
            $body = str_replace(["\\'", '"'], ["'", '\"'], $body);
        }
        $decoded = json_decode('"' . $body . '"');
        return is_string($decoded) ? $decoded : null;
    }

    /** Turn common JS object-literal syntax into JSON: unquoted keys, single quotes, trailing commas, undefined. */
    public static function relaxJson(string $js): string
    {
        $out = '';
        $length = strlen($js);
        for ($i = 0; $i < $length; ++$i) {
            $c = $js[$i];
            if ($c === '"') {
                $end = self::skipString($js, $i);
                $out .= substr($js, $i, $end - $i + 1);
                $i = $end;
                continue;
            }
            if ($c === "'") {
                $end = self::skipString($js, $i);
                $out .= json_encode(self::stringLiteral($js, $i) ?? '');
                $i = $end;
                continue;
            }
            if (ctype_alpha($c) || $c === '_' || $c === '$') {
                preg_match('/\G[A-Za-z_$][\w$]*/', $js, $m, 0, $i);
                $word = $m[0] ?? '';
                $after = ltrim(substr($js, $i + strlen($word), 3));
                if (($after[0] ?? '') === ':') {
                    $out .= '"' . $word . '"';
                } else {
                    $out .= match ($word) {
                        'undefined', 'NaN', 'Infinity' => 'null',
                        'true', 'false', 'null' => $word,
                        default => 'null',
                    };
                }
                $i += strlen($word) - 1;
                continue;
            }
            if ($c === ',' && preg_match('/\G,\s*[}\]]/', $js, $_m, 0, $i)) {
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    private static function skipString(string $code, int $start): int
    {
        $quote = $code[$start];
        $length = strlen($code);
        for ($i = $start + 1; $i < $length; ++$i) {
            $c = $code[$i];
            if ($c === '\\') {
                ++$i;
            } elseif ($c === $quote) {
                return $i;
            }
        }
        return -1;
    }
}
