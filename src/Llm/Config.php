<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * Provider-agnostic LLM settings (crawl4ai LLMConfig). Provider strings follow crawl4ai /
 * LiteLLM: "openai/gpt-4o-mini", "anthropic/claude-...", "gemini/gemini-2.5-flash",
 * "groq/...", "openrouter/vendor/model", "deepseek/deepseek-chat", "ollama/llama3",
 * "lmstudio/...", "vllm/...". A bare vendor ("anthropic") picks its default model.
 * The token may be literal, "env:VAR", or omitted (read from the vendor's usual env var).
 */
final readonly class Config
{
    /** vendor => [wire, base URL, default model, env var] */
    public const array VENDORS = [
        'openai' => [Wire::OpenAi, 'https://api.openai.com/v1', 'gpt-4o-mini', 'OPENAI_API_KEY'],
        'anthropic' => [Wire::Anthropic, 'https://api.anthropic.com/v1', 'claude-sonnet-5-5', 'ANTHROPIC_API_KEY'],
        'gemini' => [Wire::Gemini, 'https://generativelanguage.googleapis.com/v1beta', 'gemini-2.5-flash', 'GEMINI_API_KEY'],
        'google' => [Wire::Gemini, 'https://generativelanguage.googleapis.com/v1beta', 'gemini-2.5-flash', 'GEMINI_API_KEY'],
        'groq' => [Wire::OpenAi, 'https://api.groq.com/openai/v1', 'llama-3.3-70b-versatile', 'GROQ_API_KEY'],
        'openrouter' => [Wire::OpenAi, 'https://openrouter.ai/api/v1', 'openai/gpt-4o-mini', 'OPENROUTER_API_KEY'],
        'deepseek' => [Wire::OpenAi, 'https://api.deepseek.com/v1', 'deepseek-chat', 'DEEPSEEK_API_KEY'],
        'mistral' => [Wire::OpenAi, 'https://api.mistral.ai/v1', 'mistral-small-latest', 'MISTRAL_API_KEY'],
        'together' => [Wire::OpenAi, 'https://api.together.xyz/v1', 'meta-llama/Llama-3.3-70B-Instruct-Turbo', 'TOGETHER_API_KEY'],
        'xai' => [Wire::OpenAi, 'https://api.x.ai/v1', 'grok-3-mini', 'XAI_API_KEY'],
        'fireworks' => [Wire::OpenAi, 'https://api.fireworks.ai/inference/v1', 'accounts/fireworks/models/llama-v3p1-8b-instruct', 'FIREWORKS_API_KEY'],
        'ollama' => [Wire::OpenAi, 'http://localhost:11434/v1', 'llama3', null],
        'lmstudio' => [Wire::OpenAi, 'http://localhost:1234/v1', 'local-model', null],
        'vllm' => [Wire::OpenAi, 'http://localhost:8000/v1', 'default', null],
    ];
    /** Vendors whose OpenAI-compatible endpoint accepts response_format json_schema. */
    public const array NATIVE_JSON_SCHEMA = ['openai' => 1, 'openrouter' => 1, 'ollama' => 1, 'lmstudio' => 1, 'vllm' => 1, 'fireworks' => 1, 'xai' => 1];

    public string $vendor;
    public string $model;
    public Wire $wire;
    public string $baseUrl;
    private ?string $token;

    /**
     * @param list<string> $stop
     * @param array<string, string> $headers extra HTTP headers
     * @param array<string, mixed> $extra merged into every request body (provider-specific knobs)
     */
    public function __construct(
        public string $provider = 'openai/gpt-4o-mini',
        #[\SensitiveParameter] ?string $apiToken = null,
        ?string $baseUrl = null,
        public ?float $temperature = null,
        public ?int $maxTokens = null,
        public ?float $topP = null,
        public array $stop = [],
        public float $timeout = 120.0,
        public float $connectTimeout = 10.0,
        public float $backoffBaseDelay = 2.0,
        public int $backoffMaxAttempts = 3,
        public float $backoffFactor = 2.0,
        public array $headers = [],
        public array $extra = [],
        ?Wire $wire = null,
    ) {
        $parts = explode('/', $provider, 2);
        $vendor = strtolower(trim($parts[0]));
        $known = self::VENDORS[$vendor] ?? null;
        $this->vendor = $vendor;
        $this->model = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : ($known[2] ?? $provider);
        $this->wire = $wire ?? $known[0] ?? Wire::OpenAi;
        $base = $baseUrl ?? $known[1] ?? null;
        if ($base === null) {
            throw new \InvalidArgumentException("Unknown LLM provider \"$vendor\": pass a baseUrl (OpenAI-compatible by default)");
        }
        $this->baseUrl = rtrim($base, '/');
        $this->token = $apiToken;
    }

    /** Resolved API token ("env:VAR" and vendor env fallbacks), or null when none is needed/found. */
    public function apiToken(): ?string
    {
        $token = $this->token;
        if ($token !== null && str_starts_with($token, 'env:')) {
            $token = self::env(substr($token, 4));
        }
        if ($token === null || $token === '') {
            $var = self::VENDORS[$this->vendor][3] ?? strtoupper(preg_replace('/\W+/', '_', $this->vendor) ?? '') . '_API_KEY';
            $token = self::env($var) ?? ($this->wire === Wire::Gemini ? self::env('GOOGLE_API_KEY') : null);
        }
        return $token === '' ? null : $token;
    }

    /**
     * @param array{provider?: string, apiToken?: ?string, baseUrl?: ?string, temperature?: ?float, maxTokens?: ?int, topP?: ?float,
     *     stop?: list<string>, timeout?: float, connectTimeout?: float, backoffBaseDelay?: float, backoffMaxAttempts?: int,
     *     backoffFactor?: float, headers?: array<string, string>, extra?: array<string, mixed>, wire?: ?Wire} $changes
     */
    public function with(array $changes): self
    {
        $args = [
            'provider' => $this->provider, 'apiToken' => $this->token, 'baseUrl' => $this->baseUrl,
            'temperature' => $this->temperature, 'maxTokens' => $this->maxTokens, 'topP' => $this->topP, 'stop' => $this->stop,
            'timeout' => $this->timeout, 'connectTimeout' => $this->connectTimeout, 'backoffBaseDelay' => $this->backoffBaseDelay,
            'backoffMaxAttempts' => $this->backoffMaxAttempts, 'backoffFactor' => $this->backoffFactor,
            'headers' => $this->headers, 'extra' => $this->extra, 'wire' => $this->wire,
        ];
        if (isset($changes['provider']) && !isset($changes['baseUrl'])) {
            unset($args['baseUrl'], $args['wire']);
        }
        return new self(...array_merge($args, $changes));
    }

    public function __debugInfo(): array
    {
        return ['provider' => $this->provider, 'vendor' => $this->vendor, 'model' => $this->model, 'wire' => $this->wire,
            'baseUrl' => $this->baseUrl, 'apiToken' => $this->token === null ? null : '***'];
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }
        return is_string($value) && $value !== '' ? $value : null;
    }
}
