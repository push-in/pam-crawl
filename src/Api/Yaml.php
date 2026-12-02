<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

/**
 * Config-file loader: JSON, or the YAML subset crwl config files use (nested
 * maps, "- " lists of scalars or maps, quoted strings, inline [..]/{..} JSON,
 * comments). Uses ext-yaml when available.
 */
final class Yaml
{
    /** @return array<mixed> */
    public static function file(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("Cannot read {$path}.");
        }
        $text = (string) file_get_contents($path, length: 4 * 1024 * 1024);
        $trim = ltrim($text);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $data = json_decode($text, true, 64);
            if (!is_array($data)) {
                throw new \InvalidArgumentException("{$path}: invalid JSON (" . json_last_error_msg() . ').');
            }
            return $data;
        }
        return self::parse($text);
    }

    /** @return array<mixed> */
    public static function parse(string $text): array
    {
        if (function_exists('yaml_parse')) {
            $data = @yaml_parse($text);
            if (is_array($data)) {
                return $data;
            }
        }
        return self::subset($text);
    }

    /**
     * The built-in parser (used when ext-yaml is missing).
     * @return array<mixed>
     */
    public static function subset(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $no => $line) {
            $line = rtrim(self::stripComment($line));
            if (trim($line) === '' || trim($line) === '---') {
                continue;
            }
            $lines[] = [strlen($line) - strlen(ltrim($line, ' ')), ltrim($line, ' '), $no + 1];
        }
        $i = 0;
        $out = self::block($lines, $i, 0);
        return is_array($out) ? $out : [];
    }

    /** @param list<array{int, string, int}> $lines */
    private static function block(array $lines, int &$i, int $indent): mixed
    {
        if (!isset($lines[$i])) {
            return null;
        }
        $isList = str_starts_with($lines[$i][1], '- ') || $lines[$i][1] === '-';
        $out = [];
        while (isset($lines[$i]) && $lines[$i][0] >= $indent) {
            [$ind, $text, $no] = $lines[$i];
            if ($ind > $indent && $out === []) {
                $indent = $ind;
            } elseif ($ind !== $indent) {
                throw new \InvalidArgumentException("YAML line {$no}: unexpected indentation.");
            }
            if ($isList) {
                if (!str_starts_with($text, '-')) {
                    break;
                }
                $item = ltrim(substr($text, 1));
                ++$i;
                if ($item === '') {
                    $out[] = self::block($lines, $i, $indent + 1);
                } elseif (preg_match('/^([^\'"\[{][^:]*?):(\s+|$)(.*)$/', $item, $m) === 1) {
                    // "- key: value" starts a map whose other keys are indented under the dash
                    $child = $indent + 2;
                    $map = [trim($m[1]) => $m[3] === '' ? self::block($lines, $i, $child + 1) : self::scalar($m[3])];
                    if (isset($lines[$i]) && $lines[$i][0] === $child && !str_starts_with($lines[$i][1], '- ')) {
                        $rest = self::block($lines, $i, $child);
                        $map += is_array($rest) ? $rest : [];
                    }
                    $out[] = $map;
                } else {
                    $out[] = self::scalar($item);
                }
                continue;
            }
            if (preg_match('/^("[^"]*"|\'[^\']*\'|[^:]+?):(\s+|$)(.*)$/', $text, $m) !== 1) {
                throw new \InvalidArgumentException("YAML line {$no}: expected \"key: value\".");
            }
            $key = trim($m[1], '"\'');
            ++$i;
            if ($m[3] === '' || $m[3] === '|' || $m[3] === '>') {
                if ($m[3] !== '' && isset($lines[$i]) && $lines[$i][0] > $indent) {
                    $parts = [];
                    $base = $lines[$i][0];
                    while (isset($lines[$i]) && $lines[$i][0] >= $base) {
                        $parts[] = str_repeat(' ', $lines[$i][0] - $base) . $lines[$i][1];
                        ++$i;
                    }
                    $out[$key] = implode($m[3] === '|' ? "\n" : ' ', $parts);
                } else {
                    $out[$key] = isset($lines[$i]) && $lines[$i][0] > $indent ? self::block($lines, $i, $indent + 1)
                        : (isset($lines[$i]) && $lines[$i][0] === $indent && str_starts_with($lines[$i][1], '- ') ? self::block($lines, $i, $indent) : null);
                }
            } else {
                $out[$key] = self::scalar($m[3]);
            }
        }
        return $out;
    }

    private static function scalar(string $raw): mixed
    {
        $v = trim($raw);
        if (strlen($v) >= 2 && $v[0] === '"' && $v[-1] === '"') {
            return json_decode($v) ?? substr($v, 1, -1);
        }
        if (strlen($v) >= 2 && $v[0] === "'" && $v[-1] === "'") {
            return str_replace("''", "'", substr($v, 1, -1));
        }
        if ($v !== '' && ($v[0] === '[' || $v[0] === '{')) {
            $json = json_decode($v, true);
            if ($json !== null) {
                return $json;
            }
            $inner = trim(substr($v, 1, -1));
            if ($v[0] === '[') {
                return $inner === '' ? [] : array_map(self::scalar(...), Value::strings($inner));
            }
        }
        return in_array(strtolower($v), ['~', ''], true) ? null : Value::parse($v);
    }

    private static function stripComment(string $line): string
    {
        $quote = null;
        $len = strlen($line);
        for ($i = 0; $i < $len; ++$i) {
            $c = $line[$i];
            if ($quote !== null) {
                $quote = $c === $quote ? null : $quote;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '#' && ($i === 0 || $line[$i - 1] === ' ')) {
                return substr($line, 0, $i);
            }
        }
        return $line;
    }
}
