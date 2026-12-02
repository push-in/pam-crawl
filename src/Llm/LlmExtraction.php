<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Pam\Crawl\Chunk\Chunker;
use Pam\Crawl\Chunk\Merge;
use Pam\Crawl\Chunk\Regex as RegexChunker;
use Pam\Crawl\Extract\Input;
use Pam\Crawl\Page;

/**
 * crawl4ai LLMExtractionStrategy.
 *
 *   // schema mode with a PHP DTO: JSON Schema is derived from the constructor, results are hydrated
 *   $products = new LlmExtraction($cfg, schema: Product::class, instruction: 'All products')->extract($page);
 *   // block mode: semantic blocks [{index, tags, content, error}]
 *   $blocks = new LlmExtraction($cfg, type: 'block')->extract($page);
 *
 * Content is split (RegexChunking on blank lines by default), merged into ~2048-token
 * sections with 10% overlap, and the sections are sent to the LLM in parallel.
 */
final class LlmExtraction
{
    public const int CHUNK_TOKEN_THRESHOLD = 2048;
    public const float OVERLAP_RATE = 0.1;
    public const float WORD_TOKEN_RATE = 1.3;

    public private(set) TokenUsage $usage;
    /** @var list<TokenUsage> */
    public private(set) array $usages = [];

    private readonly Client $client;
    /** @var array<string, mixed>|null */
    private readonly ?array $jsonSchema;
    /** @var class-string|null */
    private readonly ?string $dtoClass;
    private readonly string $type;
    private readonly Input $input;
    private readonly Chunker $chunker;

    /**
     * @param array<string, mixed>|class-string|string|null $schema JSON Schema (array or JSON string) or a DTO class
     * @param 'schema'|'block' $type
     * @param array<string, mixed> $options extra Client::chat options (temperature, maxTokens...)
     */
    public function __construct(
        Client|Config $llm,
        public readonly ?string $instruction = null,
        array|string|null $schema = null,
        string $type = 'schema',
        public readonly int $chunkTokenThreshold = self::CHUNK_TOKEN_THRESHOLD,
        public readonly float $overlapRate = self::OVERLAP_RATE,
        public readonly float $wordTokenRate = self::WORD_TOKEN_RATE,
        public readonly bool $applyChunking = true,
        Input|string $input = Input::Markdown,
        public readonly bool $forceJson = false,
        public readonly int $concurrency = 4,
        ?Chunker $chunker = null,
        private readonly array $options = [],
    ) {
        $this->client = Client::of($llm);
        $this->usage = new TokenUsage();
        $dto = null;
        if (is_string($schema) && class_exists($schema)) {
            $dto = $schema;
            $schema = Dto::schema($schema);
        } elseif (is_string($schema)) {
            $decoded = json_decode($schema, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('schema must be a JSON Schema (array/JSON) or an existing class name');
            }
            $schema = $decoded;
        }
        $this->dtoClass = $dto;
        $this->jsonSchema = $schema;
        $this->type = $schema !== null ? 'schema' : $type;
        if (!in_array($this->type, ['schema', 'block'], true)) {
            throw new \InvalidArgumentException('type must be "schema" or "block"');
        }
        $this->input = Input::of($input);
        $this->chunker = $chunker ?? new RegexChunker();
    }

    /** @return list<array<string, mixed>|object> objects when the schema is a DTO class */
    public function extract(Page $page): array
    {
        return $this->run($page->url, [$this->input->read($page)]);
    }

    /**
     * @param list<string> $sections
     * @return list<array<string, mixed>|object>
     */
    public function run(string $url, array $sections): array
    {
        $prompts = array_map(fn (string $s) => $this->prompt($url, $s), $this->sections($sections));
        if ($prompts === []) {
            return [];
        }
        $results = $this->client->chatMany($prompts, $this->options + ['json' => $this->forceJson], $this->concurrency);
        $blocks = [];
        foreach ($results as $ix => $result) {
            if ($result instanceof LlmException) {
                $blocks[] = self::error($ix, $result->getMessage());
                continue;
            }
            $this->usages[] = $result->usage;
            $this->usage = $this->usage->plus($result->usage);
            array_push($blocks, ...$this->parse($result));
        }
        if ($this->dtoClass === null) {
            return $blocks;
        }
        $objects = [];
        foreach ($blocks as $block) {
            if (!empty($block['error']) && ($block['tags'] ?? null) === ['error']) {
                continue;
            }
            unset($block['error']);
            $object = Dto::hydrate($this->dtoClass, $block);
            if ($object !== null) {
                $objects[] = $object;
            }
        }
        return $objects;
    }

    /**
     * Split + merge into token-bounded sections (crawl4ai _merge).
     * @param list<string> $sections
     * @return list<string>
     */
    public function sections(array $sections): array
    {
        $docs = [];
        foreach ($sections as $section) {
            foreach ($this->chunker->chunk($section) as $piece) {
                $docs[] = $piece;
            }
        }
        $threshold = $this->applyChunking ? $this->chunkTokenThreshold : 1_000_000_000;
        return Merge::chunks($docs, $threshold, (int) ($threshold * $this->overlapRate), $this->wordTokenRate);
    }

    /** The exact prompt sent for one section (crawl4ai variable substitution). */
    public function prompt(string $url, string $content): string
    {
        $vars = ['{URL}' => $url, '{HTML}' => Json::escape(Json::sanitizeHtml($content))];
        $template = Prompts::PROMPT_EXTRACT_BLOCKS;
        if ($this->instruction !== null && $this->instruction !== '') {
            $vars['{REQUEST}'] = $this->instruction;
            $template = Prompts::PROMPT_EXTRACT_BLOCKS_WITH_INSTRUCTION;
        }
        if ($this->type === 'schema' && $this->jsonSchema !== null) {
            $vars['{SCHEMA}'] = Json::encode($this->jsonSchema);
            $template = Prompts::PROMPT_EXTRACT_SCHEMA_WITH_INSTRUCTION;
        }
        if ($this->type === 'schema' && $this->jsonSchema === null) {
            $template = Prompts::PROMPT_EXTRACT_INFERRED_SCHEMA;
        }
        // sequential replacement like Python's str.replace loop
        foreach ($vars as $key => $value) {
            $template = str_replace($key, $value, $template);
        }
        return $template;
    }

    /** @return list<array<string, mixed>> */
    public function parse(Completion $completion): array
    {
        $content = $completion->text;
        if (trim($content) === '') {
            return [self::error(0, 'LLM returned no content (finish_reason: ' . ($completion->finishReason ?? 'unknown') . ')')];
        }
        $xml = null;
        if ($this->forceJson) {
            $blocks = Json::decode($content);
            if (is_array($blocks) && !array_is_list($blocks)) {
                $values = array_values($blocks);
                $blocks = count($blocks) === 1 && is_array($values[0]) && array_is_list($values[0]) ? $values[0] : [$blocks];
            }
        } else {
            $xml = Json::xml('blocks', $content);
            // some models wrap each item: <blocks><block>{...}</block><block>{...}</block></blocks>
            if (preg_match('#<\s*block\s*>#i', $xml !== '' ? $xml : $content)) {
                $xml = (string) preg_replace('#</?\s*block\s*>#i', "\n", $xml !== '' ? $xml : $content);
                $blocks = null;
            } else {
                $blocks = Json::decode($xml !== '' ? $xml : $content);
            }
            if (is_array($blocks) && !array_is_list($blocks)) {
                $blocks = [$blocks];
            }
        }
        if (is_array($blocks) && array_is_list($blocks) && array_filter($blocks, 'is_array') === $blocks) {
            return array_map(static fn (array $b) => $b + ['error' => false], $blocks);
        }
        [$parsed, $unparsed] = Json::splitObjects($xml !== null && $xml !== '' ? $xml : $content);
        $out = array_values(array_filter($parsed, 'is_array'));
        if ($unparsed !== []) {
            $out[] = self::error(0, implode("\n", $unparsed));
        }
        if ($out === []) {
            $out[] = self::error(0, mb_substr($content, 0, 2000));
        }
        return $out;
    }

    /** @return array{index: int, error: true, tags: list<string>, content: string} */
    private static function error(int $index, string $content): array
    {
        return ['index' => $index, 'error' => true, 'tags' => ['error'], 'content' => $content];
    }
}
