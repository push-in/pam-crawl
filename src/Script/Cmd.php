<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/**
 * One IR command. Mutable on purpose: like crawl4ai, variable substitution rewrites
 * the args of TYPE/EVAL/SET in place, and procedure bodies share their Cmd objects.
 *
 * @internal
 */
final class Cmd
{
    /** @param list<mixed> $args */
    public function __construct(public readonly string $op, public array $args = [])
    {
    }

    public function str(int $i): string
    {
        $v = $this->args[$i] ?? '';
        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : '');
    }

    public function int(int $i): int
    {
        $v = $this->args[$i] ?? 0;
        return is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
    }

    public function cmd(int $i): ?self
    {
        $v = $this->args[$i] ?? null;
        return $v instanceof self ? $v : null;
    }
}
