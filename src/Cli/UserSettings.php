<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

/**
 * Persistent CLI defaults (crwl's USER_SETTINGS): `crawl config list|get|set`.
 * Stored as JSON in $XDG_CONFIG_HOME/pam-crawl/config.json (~/.config/pam-crawl/config.json),
 * overridable with CRAWL_CONFIG_FILE. Secrets are never printed in full; tokens are
 * best stored as an environment reference ("env:OPENAI_API_KEY").
 */
final class UserSettings
{
    /** @var array<string, array{type: 'string'|'boolean', default: string|bool, description: string, options?: list<string>, secret?: bool}> */
    public const array SETTINGS = [
        'DEFAULT_LLM_PROVIDER' => ['type' => 'string', 'default' => '', 'description' => "Default LLM provider in 'company/model' form (e.g. openai/gpt-4o-mini, ollama/qwen2.5:7b); empty = CRAWL_LLM_PROVIDER or openai/gpt-4o-mini"],
        'DEFAULT_LLM_PROVIDER_TOKEN' => ['type' => 'string', 'default' => '', 'description' => 'API token for the default LLM provider; prefer an env reference like env:OPENAI_API_KEY', 'secret' => true],
        'VERBOSE' => ['type' => 'boolean', 'default' => false, 'description' => 'Progress and summary on stderr for every crawl (-v)'],
        'BROWSER_HEADLESS' => ['type' => 'boolean', 'default' => true, 'description' => 'Run the browser headless when a crawl renders pages'],
        'BROWSER_TYPE' => ['type' => 'string', 'default' => 'auto', 'description' => 'Rendering engine: auto (Lightpanda when installed, else Chrome), chromium or lightpanda', 'options' => ['auto', 'chromium', 'lightpanda']],
        'CACHE_MODE' => ['type' => 'string', 'default' => 'bypass', 'description' => 'Default cache mode: bypass (no cache), use (read + write .cache/pam-crawl.sqlite) or refresh (fetch, then store)', 'options' => ['bypass', 'use', 'refresh']],
        'USER_AGENT_MODE' => ['type' => 'string', 'default' => 'default', 'description' => 'User-Agent: default, random (rotate realistic UAs) or mobile', 'options' => ['default', 'random', 'mobile']],
        'JSON_ENSURE_ASCII' => ['type' => 'boolean', 'default' => false, 'description' => 'Escape non-ASCII characters in JSON output (true) or keep UTF-8 (false)'],
    ];

    /** @param array<string, string|bool> $values */
    private function __construct(public readonly string $file, private array $values)
    {
    }

    public static function path(): string
    {
        $file = getenv('CRAWL_CONFIG_FILE');
        if (is_string($file) && $file !== '') {
            return $file;
        }
        $base = getenv('XDG_CONFIG_HOME');
        if (!is_string($base) || $base === '') {
            $home = getenv('HOME');
            $base = (is_string($home) && $home !== '' ? $home : sys_get_temp_dir()) . '/.config';
        }
        return rtrim($base, '/') . '/pam-crawl/config.json';
    }

    public static function load(?string $file = null): self
    {
        $file ??= self::path();
        $values = [];
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $data = $raw !== false ? json_decode($raw, true) : null;
        foreach (is_array($data) ? $data : [] as $key => $value) {
            $key = strtoupper((string) $key);
            if (isset(self::SETTINGS[$key]) && (is_string($value) || is_bool($value))) {
                $values[$key] = $value;
            }
        }
        return new self($file, $values);
    }

    public function get(string $key): string|bool
    {
        $key = self::key($key);
        return $this->values[$key] ?? self::SETTINGS[$key]['default'];
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function string(string $key): string
    {
        $v = $this->get($key);
        return is_string($v) ? $v : ($v ? 'true' : 'false');
    }

    public function isSet(string $key): bool
    {
        return array_key_exists(self::key($key), $this->values);
    }

    /** Validates, converts and saves one value (atomic write, 0600). */
    public function set(string $key, string $value): string|bool
    {
        $key = self::key($key);
        $def = self::SETTINGS[$key];
        if ($def['type'] === 'boolean') {
            $typed = match (strtolower(trim($value))) {
                'true', 'yes', '1', 'y', 'on' => true,
                'false', 'no', '0', 'n', 'off' => false,
                default => throw new UsageError("{$key} must be true or false"),
            };
        } else {
            $typed = trim($value);
            if (isset($def['options']) && !in_array($typed, $def['options'], true)) {
                throw new UsageError("{$key} must be one of: " . implode(', ', $def['options']));
            }
        }
        $this->values[$key] = $typed;
        $this->save();
        return $typed;
    }

    /** Removes a value (back to the default). */
    public function unset(string $key): void
    {
        unset($this->values[self::key($key)]);
        $this->save();
    }

    /** Value safe to print: secrets are masked, env references shown as is. */
    public function display(string $key): string
    {
        $key = self::key($key);
        $v = $this->get($key);
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (($v !== '') && (self::SETTINGS[$key]['secret'] ?? false)) {
            return self::envName($v) !== null ? $v : self::mask($v);
        }
        return $v;
    }

    /** "sk-a…(40 chars)": never more than the first 4 characters of a secret. */
    public static function mask(string $secret): string
    {
        return strlen($secret) <= 8 ? '********' : substr($secret, 0, 4) . '…(' . strlen($secret) . ' chars)';
    }

    /** Resolved LLM token: an env reference ("env:NAME" / "$NAME") is read from the environment. */
    public function llmToken(): ?string
    {
        $v = $this->string('DEFAULT_LLM_PROVIDER_TOKEN');
        if ($v === '') {
            return null;
        }
        $name = self::envName($v);
        if ($name === null) {
            return $v;
        }
        $resolved = getenv($name);
        return is_string($resolved) && $resolved !== '' ? $resolved : null;
    }

    /** Exports the LLM defaults to the environment variables the LLM client reads (explicit env vars win). */
    public function applyLlmEnv(): void
    {
        $provider = $this->string('DEFAULT_LLM_PROVIDER');
        if ($provider !== '' && !self::envSet('CRAWL_LLM_PROVIDER', 'LLM_PROVIDER')) {
            putenv('CRAWL_LLM_PROVIDER=' . $provider);
        }
        $token = $this->llmToken();
        if ($token !== null && !self::envSet('CRAWL_LLM_TOKEN', 'LLM_API_TOKEN')) {
            putenv('CRAWL_LLM_TOKEN=' . $token);
        }
    }

    public static function key(string $key): string
    {
        $key = strtoupper(str_replace('-', '_', trim($key)));
        if (!isset(self::SETTINGS[$key])) {
            throw new UsageError("Unknown setting '{$key}'. Available: " . implode(', ', array_keys(self::SETTINGS)));
        }
        return $key;
    }

    private static function envName(string $value): ?string
    {
        return preg_match('/^(?:env:|\$)([A-Za-z_][A-Za-z0-9_]*)$/', $value, $m) === 1 ? $m[1] : null;
    }

    private static function envSet(string ...$names): bool
    {
        foreach ($names as $name) {
            $v = getenv($name);
            if (is_string($v) && $v !== '') {
                return true;
            }
        }
        return false;
    }

    private function save(): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}");
        }
        ksort($this->values);
        $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($this->values === [] ? new \stdClass() : $this->values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json . "\n") === false) {
            throw new \RuntimeException("Cannot write {$this->file}");
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$this->file}");
        }
    }
}
