<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * Text embeddings over the OpenAI-compatible `/embeddings` endpoint (OpenAI, Ollama,
 * LM Studio, vLLM, Mistral, Together, OpenRouter...) and Gemini `batchEmbedContents`
 * (crawl4ai get_text_embeddings with an LLMConfig). Inputs are batched, batches run in
 * parallel with the chat client's backoff rules, and vectors are kept in a bounded LRU
 * cache so repeated texts (link anchors, queries) are embedded once per process.
 *
 *   $emb = new Embeddings(new Config('ollama/nomic-embed-text'));
 *   [$a, $b] = $emb->embedMany(['cats purr', 'kittens meow']);
 *   echo Embeddings::cosine($a, $b);
 *
 * A bare vendor ("openai", "gemini", "ollama", "mistral") picks its usual embedding model.
 */
final class Embeddings
{
    /** vendor => default embedding model */
    public const array DEFAULT_MODELS = [
        'openai' => 'text-embedding-3-small',
        'gemini' => 'text-embedding-004',
        'google' => 'text-embedding-004',
        'ollama' => 'nomic-embed-text',
        'mistral' => 'mistral-embed',
        'together' => 'BAAI/bge-base-en-v1.5',
        'openrouter' => 'openai/text-embedding-3-small',
    ];

    public private(set) TokenUsage $usage;
    public readonly string $model;
    private readonly Transport $transport;
    /** @var array<string, list<float>> LRU: oldest first */
    private array $cache = [];

    public function __construct(
        public readonly Config $config = new Config('ollama/nomic-embed-text'),
        ?Transport $transport = null,
        /** texts per HTTP request */
        public readonly int $batchSize = 64,
        /** vectors kept in memory (0 disables the cache) */
        public readonly int $cacheSize = 1024,
        public readonly int $concurrency = 4,
        /** output dimensions for models that support truncation (OpenAI text-embedding-3, Gemini) */
        public readonly ?int $dimensions = null,
        /** characters per input; longer texts are cut (providers reject over-long inputs) */
        public readonly int $maxChars = 8000,
    ) {
        if ($config->wire === Wire::Anthropic) {
            throw new \InvalidArgumentException('Anthropic has no embeddings endpoint: use an OpenAI-compatible, Ollama or Gemini provider');
        }
        $this->transport = $transport ?? new CurlTransport();
        $this->usage = new TokenUsage();
        $this->model = str_contains($config->provider, '/') ? $config->model : (self::DEFAULT_MODELS[$config->vendor] ?? $config->model);
    }

    public static function of(self|Config|string $embeddings): self
    {
        return match (true) {
            $embeddings instanceof self => $embeddings,
            $embeddings instanceof Config => new self($embeddings),
            default => new self(new Config($embeddings)),
        };
    }

    /** @return list<float> */
    public function embed(string $text): array
    {
        return $this->embedMany([$text])[0];
    }

    /**
     * Embeds texts in input order; cached texts skip the network.
     *
     * @param array<int, string> $texts
     * @return list<list<float>>
     * @throws LlmException when a batch fails after retries
     */
    public function embedMany(array $texts): array
    {
        $texts = array_values($texts);
        $out = [];
        $missing = [];
        foreach ($texts as $i => $text) {
            $key = $this->key($text);
            if (isset($this->cache[$key])) {
                $vector = $this->cache[$key];
                unset($this->cache[$key]);
                $this->cache[$key] = $vector;
                $out[$i] = $vector;
            } else {
                $missing[$key][] = $i;
            }
        }
        if ($missing !== []) {
            $keys = array_keys($missing);
            $batches = array_chunk($keys, max(1, $this->batchSize));
            $requests = array_map(fn (array $batch): HttpRequest => $this->request(
                array_map(static fn (string $k): string => $texts[$missing[$k][0]], $batch),
            ), $batches);
            foreach ($this->send($requests) as $b => $response) {
                $vectors = $this->parse($response, count($batches[$b]));
                foreach ($batches[$b] as $j => $key) {
                    foreach ($missing[$key] as $i) {
                        $out[$i] = $vectors[$j];
                    }
                    $this->remember($key, $vectors[$j]);
                }
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Builds the provider request for one batch (public for inspection and tests).
     *
     * @param list<string> $texts
     */
    public function request(array $texts): HttpRequest
    {
        $cfg = $this->config;
        $texts = array_map(fn (string $t): string => $this->clip($t), $texts);
        $token = $cfg->apiToken();
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($cfg->wire === Wire::Gemini) {
            if ($token === null) {
                throw new LlmException('Missing API key for ' . $cfg->vendor . ' (set GEMINI_API_KEY or pass apiToken)');
            }
            $model = str_starts_with($this->model, 'models/') ? $this->model : 'models/' . $this->model;
            $body = ['requests' => array_map(fn (string $t): array => array_filter([
                'model' => $model,
                'content' => ['parts' => [['text' => $t]]],
                'outputDimensionality' => $this->dimensions,
            ], static fn (mixed $v): bool => $v !== null), $texts)];
            $headers['x-goog-api-key'] = $token;
            $url = $cfg->baseUrl . '/' . $model . ':batchEmbedContents';
        } else {
            $body = ['model' => $this->model, 'input' => $texts];
            if ($this->dimensions !== null) {
                $body['dimensions'] = $this->dimensions;
            }
            if ($token !== null) {
                $headers['Authorization'] = 'Bearer ' . $token;
            } elseif (!in_array($cfg->vendor, ['ollama', 'lmstudio', 'vllm'], true) && !preg_match('#^https?://(localhost|127\.|\[::1\])#', $cfg->baseUrl)) {
                throw new LlmException('Missing API key for ' . $cfg->vendor . ' (set ' . (Config::VENDORS[$cfg->vendor][3] ?? 'the API key') . ' or pass apiToken)');
            }
            $url = $cfg->baseUrl . '/embeddings';
        }
        $encoded = json_encode(array_replace_recursive($body, $cfg->extra), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            throw new LlmException('Could not encode request: ' . json_last_error_msg());
        }
        return new HttpRequest($url, $encoded, $cfg->headers + $headers, 'POST', $cfg->timeout, $cfg->connectTimeout);
    }

    /**
     * @return list<list<float>> one vector per input, input order
     * @throws LlmException
     */
    public function parse(HttpResponse $response, int $expected): array
    {
        if (!$response->ok()) {
            $data = json_decode($response->body, true);
            $message = is_array($data) ? Value::str(Value::at($data, 'error', 'message') ?? $data['error'] ?? '') : mb_substr(trim($response->body), 0, 300);
            throw new LlmException('Embeddings HTTP ' . $response->status . ($response->error !== null ? ': ' . $response->error : ($message !== '' ? ': ' . $message : '')), $response->status, $response->retryable());
        }
        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            throw new LlmException('Invalid JSON from ' . $this->config->vendor . ' embeddings: ' . mb_substr($response->body, 0, 200), $response->status);
        }
        $vectors = [];
        if ($this->config->wire === Wire::Gemini) {
            foreach (Value::arr($data['embeddings'] ?? []) as $item) {
                $vectors[] = self::floats(Value::at($item, 'values'));
            }
        } else {
            $rows = Value::arr($data['data'] ?? []);
            usort($rows, static fn (mixed $a, mixed $b): int => Value::int(Value::at($a, 'index')) <=> Value::int(Value::at($b, 'index')));
            foreach ($rows as $item) {
                $vectors[] = self::floats(Value::at($item, 'embedding'));
            }
            $u = Value::arr($data['usage'] ?? []);
            $prompt = Value::int($u['prompt_tokens'] ?? 0);
            $this->usage = $this->usage->plus(new TokenUsage($prompt, 0, Value::int($u['total_tokens'] ?? $prompt), 1));
        }
        if (count($vectors) !== $expected || in_array([], $vectors, true)) {
            throw new LlmException("Embeddings response has " . count($vectors) . " vectors for $expected inputs");
        }
        return $vectors;
    }

    /**
     * Cosine similarity in [-1, 1]; 0 when either vector is all zeros.
     *
     * @param array<int, float|int> $a
     * @param array<int, float|int> $b
     */
    public static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        foreach ($a as $i => $x) {
            $y = $b[$i] ?? 0.0;
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }
        $norm = sqrt($na) * sqrt($nb);
        return $norm > 0.0 ? $dot / $norm : 0.0;
    }

    /**
     * Unit-length copy (dot product of normalized vectors = cosine).
     *
     * @param array<int, float|int> $v
     * @return list<float>
     */
    public static function normalize(array $v): array
    {
        $sum = 0.0;
        foreach ($v as $x) {
            $sum += $x * $x;
        }
        $norm = sqrt($sum) + 1e-12;
        return array_values(array_map(static fn (float|int $x): float => $x / $norm, $v));
    }

    /**
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    public static function dot(array $a, array $b): float
    {
        $dot = 0.0;
        foreach ($a as $i => $x) {
            $dot += $x * ($b[$i] ?? 0.0);
        }
        return $dot;
    }

    public function cached(): int
    {
        return count($this->cache);
    }

    /**
     * Sends with retries (429/5xx/network, exponential backoff like Client).
     *
     * @param list<HttpRequest> $requests
     * @return list<HttpResponse>
     */
    private function send(array $requests): array
    {
        $results = [];
        $attempts = array_fill(0, count($requests), 0);
        $pending = array_keys($requests);
        $maxAttempts = max(1, $this->config->backoffMaxAttempts);
        while ($pending !== []) {
            $responses = $this->transport->send(array_map(static fn (int $i): HttpRequest => $requests[$i], $pending), $this->concurrency);
            $retry = [];
            $wait = 0.0;
            foreach ($pending as $j => $i) {
                $response = $responses[$j] ?? new HttpResponse(0, '', [], 'transport returned no response');
                ++$attempts[$i];
                if (!$response->ok() && $response->retryable() && $attempts[$i] < $maxAttempts) {
                    $retry[] = $i;
                    $delay = $this->config->backoffBaseDelay * $this->config->backoffFactor ** ($attempts[$i] - 1);
                    $wait = max($wait, min(60.0, max($delay, $response->retryAfter() ?? 0.0)));
                    continue;
                }
                $results[$i] = $response;
            }
            if ($retry !== [] && $wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
            $pending = $retry;
        }
        ksort($results);
        return array_values($results);
    }

    /** @param list<float> $vector */
    private function remember(string $key, array $vector): void
    {
        if ($this->cacheSize <= 0) {
            return;
        }
        unset($this->cache[$key]);
        $this->cache[$key] = $vector;
        while (count($this->cache) > $this->cacheSize) {
            unset($this->cache[array_key_first($this->cache)]);
        }
    }

    private function key(string $text): string
    {
        return 'k' . hash('xxh128', $this->model . "\0" . ($this->dimensions ?? '') . "\0" . $this->clip($text));
    }

    private function clip(string $text): string
    {
        $text = trim($text);
        $text = $text === '' ? ' ' : $text;
        return mb_strlen($text) > $this->maxChars ? mb_substr($text, 0, $this->maxChars) : $text;
    }

    /** @return list<float> */
    private static function floats(mixed $values): array
    {
        $out = [];
        foreach (Value::arr($values) as $v) {
            $out[] = is_float($v) || is_int($v) ? (float) $v : Value::float($v);
        }
        return $out;
    }
}
