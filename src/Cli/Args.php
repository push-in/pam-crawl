<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

/**
 * Small declarative argv parser (GNU style): --long value, --long=value,
 * -s value, -svalue, multi-letter short aliases (-bc), --no-flag, repeatable
 * options and "--" to end options.
 */
final class Args
{
    public const string FLAG = 'flag';
    public const string VALUE = 'value';
    public const string LIST = 'list';
    /** value is optional: taken only from "=" or from a next token that is not an option or URL */
    public const string OPTIONAL = 'optional';

    /**
     * @param list<string> $positional
     * @param array<string, mixed> $options canonical long name => value
     */
    private function __construct(public readonly array $positional, public readonly array $options)
    {
    }

    /**
     * @param list<string> $argv arguments without the program name
     * @param array<string, array{0: string, 1?: list<string>, 2?: mixed}> $spec long => [kind, aliases, default]
     */
    public static function parse(array $argv, array $spec): self
    {
        $alias = [];
        foreach ($spec as $long => $def) {
            $alias['--' . $long] = $long;
            foreach ($def[1] ?? [] as $a) {
                $alias[$a] = $long;
            }
        }
        $options = [];
        $positional = [];
        $n = count($argv);
        for ($i = 0; $i < $n; ++$i) {
            $arg = $argv[$i];
            if ($arg === '--') {
                array_push($positional, ...array_slice($argv, $i + 1));
                break;
            }
            if ($arg === '-' || $arg === '' || $arg[0] !== '-') {
                $positional[] = $arg;
                continue;
            }
            $value = null;
            $name = $arg;
            if (str_contains($arg, '=') && str_starts_with($arg, '-')) {
                [$name, $value] = explode('=', $arg, 2);
            }
            $long = $alias[$name] ?? null;
            if ($long === null && str_starts_with($name, '--no-') && isset($spec[substr($name, 5)]) && $spec[substr($name, 5)][0] === self::FLAG) {
                $options[substr($name, 5)] = false;
                continue;
            }
            if ($long === null && !str_starts_with($name, '--') && strlen($name) > 2 && isset($alias[substr($name, 0, 2)])) {
                // -ofile / -O./out.md
                $long = $alias[substr($name, 0, 2)];
                if ($spec[$long][0] !== self::FLAG && $value === null) {
                    $value = substr($name, 2);
                } else {
                    $long = null;
                }
            }
            if ($long === null) {
                throw new UsageError("Unknown option {$name}");
            }
            $kind = $spec[$long][0];
            if ($kind === self::FLAG) {
                if ($value !== null) {
                    $options[$long] = \Pam\Crawl\Api\Value::bool($value);
                } else {
                    $options[$long] = true;
                }
                continue;
            }
            if ($value === null) {
                $next = $argv[$i + 1] ?? null;
                $takes = $next !== null && ($kind !== self::OPTIONAL || (!str_starts_with($next, '-') && !str_contains($next, '://')));
                if ($takes) {
                    $value = $next;
                    ++$i;
                } elseif ($kind === self::OPTIONAL) {
                    $value = '';
                } else {
                    throw new UsageError("Option {$name} requires a value");
                }
            }
            if ($kind === self::LIST) {
                $prev = $options[$long] ?? [];
                $options[$long] = [...(is_array($prev) ? $prev : []), $value];
            } else {
                $options[$long] = $value;
            }
        }
        foreach ($spec as $long => $def) {
            if (!array_key_exists($long, $options) && array_key_exists(2, $def)) {
                $options[$long] = $def[2];
            }
        }
        return new self($positional, $options);
    }

    public function has(string $name): bool
    {
        return isset($this->options[$name]) && $this->options[$name] !== false;
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }

    public function string(string $name, ?string $default = null): ?string
    {
        $v = $this->options[$name] ?? null;
        return is_string($v) ? $v : $default;
    }

    public function int(string $name, ?int $default = null): ?int
    {
        $v = $this->options[$name] ?? null;
        if ($v === null) {
            return $default;
        }
        if (!is_numeric($v) || (int) $v != $v) {
            throw new UsageError("--{$name} must be an integer");
        }
        return (int) $v;
    }

    public function float(string $name, ?float $default = null): ?float
    {
        $v = $this->options[$name] ?? null;
        if ($v === null) {
            return $default;
        }
        if (!is_numeric($v)) {
            throw new UsageError("--{$name} must be a number");
        }
        return (float) $v;
    }

    /** @return list<string> */
    public function list(string $name): array
    {
        $v = $this->options[$name] ?? [];
        $text = \Pam\Crawl\Api\Value::text(...);
        return is_array($v) ? array_values(array_map($text, $v)) : [$text($v)];
    }

    /** @param list<string> $allowed */
    public function choice(string $name, array $allowed, ?string $default = null): ?string
    {
        $v = $this->string($name, $default);
        if ($v !== null && !in_array($v, $allowed, true)) {
            throw new UsageError("--{$name} must be one of: " . implode(', ', $allowed));
        }
        return $v;
    }
}
