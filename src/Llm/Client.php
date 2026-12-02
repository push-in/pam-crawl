<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * Dependency-free LLM client speaking the OpenAI-compatible, Anthropic Messages and
 * Gemini generateContent wire formats over curl. Retries 429/5xx/network errors with
 * exponential backoff (crawl4ai perform_completion_with_backoff: base 2s, factor 2,
 * 3 attempts; Retry-After honoured, capped at 60s) and runs batches in parallel.
 *
 *   $llm = new Client(new Config('anthropic'));
 *   $answer = $llm->chat('Say hi')->text;
 *   $json = $llm->chat([['role' => 'system', 'content' => '...'], ['role' => 'user', 'content' => '...']], ['json' => true])->json();
 *
 * Options: json (bool), schema (JSON schema array; implies json), schemaName, temperature,
 * maxTokens, topP, stop, model, system (string prepended as system message), extra (body merge).
 */
final class Client
{
    public private(set) TokenUsage $usage;
    private readonly Transport $transport;

    public function __construct(public readonly Config $config, ?Transport $transport = null)
    {
        $this->transport = $transport ?? new CurlTransport();
        $this->usage = new TokenUsage();
    }

    public static function of(self|Config $llm): self
    {
        return $llm instanceof self ? $llm : new self($llm);
    }

    /**
     * @param string|list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     */
    public function chat(string|array $messages, array $options = []): Completion
    {
        $result = $this->chatMany([$messages], $options, 1)[0];
        if ($result instanceof LlmException) {
            throw $result;
        }
        return $result;
    }

    /**
     * Runs several conversations in parallel (bounded), each with its own retries.
     *
     * @param array<int, string|list<array{role: string, content: string}>> $batch
     * @param array<string, mixed> $options
     * @return list<Completion|LlmException> same order as $batch
     */
    public function chatMany(array $batch, array $options = [], int $concurrency = 4): array
    {
        $batch = array_values($batch);
        $requests = [];
        $results = [];
        foreach ($batch as $i => $messages) {
            try {
                $requests[$i] = $this->request($messages, $options);
            } catch (LlmException $e) {
                $results[$i] = $e;
            }
        }
        $attempts = array_fill_keys(array_keys($requests), 0);
        $pending = array_keys($requests);
        $maxAttempts = max(1, $this->config->backoffMaxAttempts);
        while ($pending !== []) {
            $responses = $this->transport->send(array_map(static fn (int $i) => $requests[$i], $pending), $concurrency);
            $retry = [];
            $wait = 0.0;
            foreach ($pending as $j => $i) {
                $response = $responses[$j] ?? new HttpResponse(0, '', [], 'transport returned no response');
                ++$attempts[$i];
                if ($response->ok()) {
                    try {
                        $completion = $this->parse($response);
                        $this->usage = $this->usage->plus($completion->usage);
                        $results[$i] = $completion;
                    } catch (LlmException $e) {
                        $results[$i] = $e;
                    }
                    continue;
                }
                if ($response->retryable() && $attempts[$i] < $maxAttempts) {
                    $retry[] = $i;
                    $delay = $this->config->backoffBaseDelay * $this->config->backoffFactor ** ($attempts[$i] - 1);
                    $wait = max($wait, min(60.0, max($delay, $response->retryAfter() ?? 0.0)));
                    continue;
                }
                $results[$i] = self::failure($response);
            }
            if ($retry !== [] && $wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
            $pending = $retry;
        }
        ksort($results);
        return array_values($results);
    }

    /**
     * Builds the provider HTTP request (public for inspection and tests).
     *
     * @param string|list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     */
    public function request(string|array $messages, array $options = []): HttpRequest
    {
        $cfg = $this->config;
        $messages = self::normalize($messages, Value::strOrNull($options['system'] ?? null));
        $schema = isset($options['schema']) && is_array($options['schema']) ? Value::map($options['schema']) : null;
        $json = $schema !== null || !empty($options['json']);
        $model = Value::str($options['model'] ?? $cfg->model);
        $temperature = $options['temperature'] ?? $cfg->temperature;
        $maxTokens = $options['maxTokens'] ?? $cfg->maxTokens;
        $topP = $options['topP'] ?? $cfg->topP;
        $stop = Value::arr($options['stop'] ?? $cfg->stop);
        $token = $cfg->apiToken();
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        switch ($cfg->wire) {
            case Wire::Anthropic:
                if ($token === null) {
                    throw new LlmException('Missing API key for ' . $cfg->vendor . ' (set ANTHROPIC_API_KEY or pass apiToken)');
                }
                $system = [];
                $turns = [];
                foreach ($messages as $m) {
                    if ($m['role'] === 'system') {
                        $system[] = $m['content'];
                        continue;
                    }
                    $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
                    $last = count($turns) - 1;
                    if ($last >= 0 && $turns[$last]['role'] === $role) {
                        $turns[$last]['content'] .= "\n\n" . $m['content'];
                    } else {
                        $turns[] = ['role' => $role, 'content' => $m['content']];
                    }
                }
                if ($turns === [] || $turns[0]['role'] !== 'user') {
                    array_unshift($turns, ['role' => 'user', 'content' => '(continue)']);
                }
                if ($json) {
                    $system[] = self::jsonInstruction($schema);
                }
                $body = ['model' => $model, 'max_tokens' => Value::int($maxTokens ?? 8192), 'messages' => $turns];
                if ($system !== []) {
                    $body['system'] = implode("\n\n", $system);
                }
                if ($temperature !== null) {
                    $body['temperature'] = Value::float($temperature);
                } elseif ($topP !== null) {
                    $body['top_p'] = Value::float($topP);
                }
                if ($stop !== []) {
                    $body['stop_sequences'] = array_values($stop);
                }
                $headers += ['x-api-key' => $token, 'anthropic-version' => '2023-06-01'];
                $url = $cfg->baseUrl . '/messages';
                break;

            case Wire::Gemini:
                if ($token === null) {
                    throw new LlmException('Missing API key for ' . $cfg->vendor . ' (set GEMINI_API_KEY or pass apiToken)');
                }
                $system = [];
                $contents = [];
                foreach ($messages as $m) {
                    if ($m['role'] === 'system') {
                        $system[] = $m['content'];
                        continue;
                    }
                    $contents[] = ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]];
                }
                if ($json && $schema !== null) {
                    $system[] = self::jsonInstruction($schema);
                }
                $generation = [];
                if ($temperature !== null) {
                    $generation['temperature'] = Value::float($temperature);
                }
                if ($topP !== null) {
                    $generation['topP'] = Value::float($topP);
                }
                if ($maxTokens !== null) {
                    $generation['maxOutputTokens'] = Value::int($maxTokens);
                }
                if ($stop !== []) {
                    $generation['stopSequences'] = array_values($stop);
                }
                if ($json) {
                    $generation['responseMimeType'] = 'application/json';
                }
                $body = ['contents' => $contents];
                if ($system !== []) {
                    $body['systemInstruction'] = ['parts' => [['text' => implode("\n\n", $system)]]];
                }
                if ($generation !== []) {
                    $body['generationConfig'] = $generation;
                }
                $headers['x-goog-api-key'] = $token;
                $url = $cfg->baseUrl . '/models/' . rawurlencode($model) . ':generateContent';
                break;

            default:
                if ($cfg->vendor === 'ollama' && ($options['ollamaNative'] ?? true) !== false) {
                    // Ollama's OpenAI endpoint silently truncates prompts to the server's default
                    // context (often 4096 tokens); its native API lets us size num_ctx per request.
                    $chars = 0;
                    foreach (self::normalize($messages, null) as $m) {
                        $chars += strlen($m['content']);
                    }
                    $need = (int) ceil($chars / 3.2) + ($maxTokens !== null ? Value::int($maxTokens) : 2048) + 256;
                    $ctx = Value::int($options['numCtx'] ?? max(4096, (int) (ceil($need / 2048) * 2048)));
                    $opts = ['num_ctx' => min($ctx, 131072)];
                    if ($temperature !== null) {
                        $opts['temperature'] = Value::float($temperature);
                    }
                    if ($topP !== null) {
                        $opts['top_p'] = Value::float($topP);
                    }
                    if ($maxTokens !== null) {
                        $opts['num_predict'] = Value::int($maxTokens);
                    }
                    if ($stop !== []) {
                        $opts['stop'] = array_values($stop);
                    }
                    $body = ['model' => $model, 'messages' => $messages, 'stream' => false, 'options' => $opts];
                    if ($schema !== null) {
                        $body['format'] = $schema;
                    } elseif ($json) {
                        $body['format'] = 'json';
                    }
                    $url = (string) preg_replace('#/v1/?$#', '', $cfg->baseUrl) . '/api/chat';
                    if ($token !== null) {
                        $headers['Authorization'] = 'Bearer ' . $token;
                    }
                    break;
                }
                $native = isset(Config::NATIVE_JSON_SCHEMA[$cfg->vendor]);
                if ($schema !== null && !$native) {
                    $messages = self::normalize($messages, self::jsonInstruction($schema));
                }
                $body = ['model' => $model, 'messages' => $messages];
                if ($temperature !== null) {
                    $body['temperature'] = Value::float($temperature);
                }
                if ($topP !== null) {
                    $body['top_p'] = Value::float($topP);
                }
                if ($maxTokens !== null) {
                    $body[$cfg->vendor === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = Value::int($maxTokens);
                }
                if ($stop !== []) {
                    $body['stop'] = array_values($stop);
                }
                if ($schema !== null && $native) {
                    $body['response_format'] = ['type' => 'json_schema', 'json_schema' => [
                        'name' => preg_replace('/[^A-Za-z0-9_-]/', '_', Value::str($options['schemaName'] ?? $schema['title'] ?? 'result')),
                        'schema' => $schema,
                        'strict' => false,
                    ]];
                } elseif ($json) {
                    $body['response_format'] = ['type' => 'json_object'];
                }
                if ($token !== null) {
                    $headers['Authorization'] = 'Bearer ' . $token;
                } elseif (!in_array($cfg->vendor, ['ollama', 'lmstudio', 'vllm'], true) && !str_starts_with($cfg->baseUrl, 'http://localhost') && !str_starts_with($cfg->baseUrl, 'http://127.')) {
                    throw new LlmException('Missing API key for ' . $cfg->vendor . ' (set ' . (Config::VENDORS[$cfg->vendor][3] ?? 'the API key') . ' or pass apiToken)');
                }
                if ($cfg->vendor === 'openrouter') {
                    $headers += ['X-Title' => 'pam-crawl'];
                }
                $url = $cfg->baseUrl . '/chat/completions';
        }
        $body = array_replace_recursive($body, $cfg->extra, (array) ($options['extra'] ?? []));
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === false) {
            throw new LlmException('Could not encode request: ' . json_last_error_msg());
        }
        return new HttpRequest($url, $encoded, $cfg->headers + $headers, 'POST', $cfg->timeout, $cfg->connectTimeout);
    }

    /** Parses a successful provider response. */
    public function parse(HttpResponse $response): Completion
    {
        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            throw new LlmException('Invalid JSON from ' . $this->config->vendor . ': ' . mb_substr($response->body, 0, 200), $response->status);
        }
        switch ($this->config->wire) {
            case Wire::Anthropic:
                $text = '';
                foreach (Value::arr($data['content'] ?? []) as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'text') {
                        $text .= Value::str($block['text'] ?? '');
                    }
                }
                $u = Value::arr($data['usage'] ?? []);
                $cacheRead = Value::int($u['cache_read_input_tokens'] ?? 0);
                $cacheWrite = Value::int($u['cache_creation_input_tokens'] ?? 0);
                $prompt = Value::int($u['input_tokens'] ?? 0) + $cacheRead + $cacheWrite;
                $completion = Value::int($u['output_tokens'] ?? 0);
                $usage = new TokenUsage($prompt, $completion, $prompt + $completion, 1, array_filter(['cached_tokens' => $cacheRead, 'cache_creation_tokens' => $cacheWrite]));
                return new Completion($text, $usage, Value::str($data['model'] ?? $this->config->model), Value::strOrNull($data['stop_reason'] ?? null), Value::map($data));

            case Wire::Gemini:
                $candidate = Value::arr(Value::at($data, 'candidates', 0));
                $text = '';
                foreach (Value::arr(Value::at($candidate, 'content', 'parts')) as $part) {
                    if (is_array($part) && empty($part['thought'])) {
                        $text .= Value::str($part['text'] ?? '');
                    }
                }
                $blockReason = Value::at($data, 'promptFeedback', 'blockReason');
                if ($candidate === [] && $blockReason !== null) {
                    throw new LlmException('Gemini blocked the prompt: ' . Value::str($blockReason), $response->status);
                }
                $u = Value::arr($data['usageMetadata'] ?? []);
                $prompt = Value::int($u['promptTokenCount'] ?? 0);
                $thoughts = Value::int($u['thoughtsTokenCount'] ?? 0);
                $completion = Value::int($u['candidatesTokenCount'] ?? 0) + $thoughts;
                $usage = new TokenUsage($prompt, $completion, Value::int($u['totalTokenCount'] ?? $prompt + $completion), 1,
                    array_filter(['cached_tokens' => Value::int($u['cachedContentTokenCount'] ?? 0)]), array_filter(['reasoning_tokens' => $thoughts]));
                return new Completion($text, $usage, Value::str($data['modelVersion'] ?? $this->config->model), Value::strOrNull($candidate['finishReason'] ?? null), Value::map($data));

            default:
                if (isset($data['message']) && isset($data['done']) && !isset($data['choices'])) { // Ollama native /api/chat
                    $prompt = Value::int($data['prompt_eval_count'] ?? 0);
                    $completion = Value::int($data['eval_count'] ?? 0);
                    return new Completion(Value::str(Value::at($data, 'message', 'content') ?? ''), new TokenUsage($prompt, $completion, $prompt + $completion, 1),
                        Value::str($data['model'] ?? $this->config->model), Value::strOrNull($data['done_reason'] ?? null), Value::map($data));
                }
                if (isset($data['error']) && !isset($data['choices'])) {
                    throw new LlmException('Provider error: ' . self::errorMessage(Value::map($data)), $response->status);
                }
                $choice = Value::arr(Value::at($data, 'choices', 0));
                $content = Value::at($choice, 'message', 'content') ?? '';
                if (is_array($content)) {
                    $content = implode('', array_map(static fn ($p) => is_array($p) ? Value::str($p['text'] ?? '') : Value::str($p), $content));
                }
                $u = Value::arr($data['usage'] ?? []);
                $prompt = Value::int($u['prompt_tokens'] ?? 0);
                $completion = Value::int($u['completion_tokens'] ?? 0);
                $usage = new TokenUsage($prompt, $completion, Value::int($u['total_tokens'] ?? $prompt + $completion), 1,
                    self::counts($u['prompt_tokens_details'] ?? []),
                    self::counts($u['completion_tokens_details'] ?? []));
                return new Completion(Value::str($content), $usage, Value::str($data['model'] ?? $this->config->model), Value::strOrNull($choice['finish_reason'] ?? null), Value::map($data));
        }
    }

    /**
     * Numeric entries of a token-details object, as ints.
     *
     * @return array<string, int>
     */
    private static function counts(mixed $details): array
    {
        $out = [];
        foreach (Value::map($details) as $k => $v) {
            if (is_numeric($v)) {
                $out[$k] = (int) $v;
            }
        }
        return $out;
    }

    /**
     * Untrusted caller input: entries are coerced to role/content strings.
     *
     * @param string|array<mixed> $messages
     * @return list<array{role: string, content: string}>
     */
    private static function normalize(string|array $messages, ?string $system): array
    {
        $list = is_string($messages) ? [['role' => 'user', 'content' => $messages]] : [];
        if (is_array($messages)) {
            foreach ($messages as $m) {
                $list[] = is_array($m)
                    ? ['role' => Value::str($m['role'] ?? 'user'), 'content' => Value::str($m['content'] ?? '')]
                    : ['role' => 'user', 'content' => ''];
            }
        }
        if ($system !== null && $system !== '') {
            if (($list[0]['role'] ?? '') === 'system') {
                $list[0]['content'] .= "\n\n" . $system;
            } else {
                array_unshift($list, ['role' => 'system', 'content' => $system]);
            }
        }
        return $list;
    }

    /** @param array<string, mixed>|null $schema */
    private static function jsonInstruction(?array $schema): string
    {
        $text = 'Respond with a single valid JSON value only: no prose, no markdown code fences.';
        if ($schema !== null) {
            $text .= "\nThe JSON must conform to this JSON Schema:\n" . Json::encode($schema);
        }
        return $text;
    }

    private static function failure(HttpResponse $response): LlmException
    {
        if ($response->error !== null) {
            return new LlmException('LLM request failed: ' . $response->error, 0, true);
        }
        $data = json_decode($response->body, true);
        $message = is_array($data) ? self::errorMessage(Value::map($data)) : mb_substr(trim($response->body), 0, 300);
        return new LlmException('LLM HTTP ' . $response->status . ($message !== '' ? ': ' . $message : ''), $response->status, $response->retryable());
    }

    /** @param array<string, mixed> $data */
    private static function errorMessage(array $data): string
    {
        $error = $data['error'] ?? $data;
        if (is_array($error)) {
            return Value::str($error['message'] ?? $error['type'] ?? json_encode($error));
        }
        return is_scalar($error) ? (string) $error : '';
    }
}
