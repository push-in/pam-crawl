<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

/**
 * Per-user data locations shared with the browser plugin:
 * $XDG_DATA_HOME/pam-crawl (~/.local/share/pam-crawl) holds browser profiles
 * (profiles/<name>) and the builtin CDP browser (builtin-browser/state.json).
 */
final class Paths
{
    public static function dataDir(): string
    {
        $base = getenv('XDG_DATA_HOME');
        if (!is_string($base) || $base === '') {
            $home = getenv('HOME');
            $base = (is_string($home) && $home !== '' ? $home : sys_get_temp_dir()) . '/.local/share';
        }
        return rtrim($base, '/') . '/pam-crawl';
    }

    public static function profilesDir(): string
    {
        return self::dataDir() . '/profiles';
    }

    /** Profile names: letters, digits, dot, dash, underscore (no paths). */
    public static function validProfileName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $name) === 1;
    }

    /** Directory of a profile given by name (under profilesDir) or by path; must exist. */
    public static function profile(string $nameOrPath): string
    {
        if (str_contains($nameOrPath, '/')) {
            $dir = $nameOrPath;
        } elseif (self::validProfileName($nameOrPath)) {
            $dir = self::profilesDir() . '/' . $nameOrPath;
        } else {
            throw new UsageError("invalid profile name '{$nameOrPath}'");
        }
        if (!is_dir($dir)) {
            throw new UsageError("profile '{$nameOrPath}' not found; create it with `crawl profiles create {$nameOrPath}`");
        }
        return (string) (realpath($dir) ?: $dir);
    }

    public static function builtinDir(): string
    {
        return self::dataDir() . '/builtin-browser';
    }

    public static function builtinStateFile(): string
    {
        return self::builtinDir() . '/state.json';
    }

    /** @return array<string, mixed>|null the builtin browser state file, if any */
    public static function builtinState(): ?array
    {
        $raw = @file_get_contents(self::builtinStateFile());
        $data = $raw !== false ? json_decode($raw, true) : null;
        return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : null;
    }

    /** CDP websocket of the running builtin browser (`crawl browser start`). */
    public static function builtinCdpUrl(): string
    {
        $state = self::builtinState();
        $url = $state['ws_url'] ?? null;
        $pid = $state['pid'] ?? null;
        $alive = is_int($pid) && $pid > 0 && (!function_exists('posix_kill') || @posix_kill($pid, 0));
        if (!is_string($url) || !$alive) {
            throw new UsageError('no builtin browser is running; start one with `crawl browser start`');
        }
        return $url;
    }
}
