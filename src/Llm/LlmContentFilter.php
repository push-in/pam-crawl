<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Dom\Element;
use Pam\Crawl\Chunk\Merge;
use Pam\Crawl\Content\Filter;
use Pam\Crawl\Page;

/**
 * crawl4ai LLMContentFilter: an LLM rewrites the cleaned HTML into focused Markdown.
 * As a Content\Filter the Markdown is rendered back to minimal HTML, so
 * `$page->markdown(filter: new LlmContentFilter($cfg, 'Only the recipe'))` yields the
 * LLM's Markdown through the normal converter. Results are cached by md5(html + instruction)
 * in memory (bounded) and, when `cacheDir` is set, on disk.
 */
final class LlmContentFilter implements Filter
{
    public const string DEFAULT_INSTRUCTION = 'Convert this HTML into clean, relevant markdown, removing any noise or irrelevant content.';
    private const int MEMORY_CACHE = 64;

    public private(set) TokenUsage $usage;
    /** @var array<string, list<string>> */
    private static array $memory = [];
    private readonly Client $client;

    /** @param array<string, mixed> $options extra Client::chat options */
    public function __construct(
        Client|Config $llm,
        public readonly ?string $instruction = null,
        public readonly int $chunkTokenThreshold = 1_000_000_000,
        public readonly float $overlapRate = 0.1,
        public readonly float $wordTokenRate = 1.3,
        public readonly ?string $cacheDir = null,
        public readonly bool $ignoreCache = false,
        public readonly int $concurrency = 4,
        private readonly array $options = [],
    ) {
        $this->client = Client::of($llm);
        $this->usage = new TokenUsage();
    }

    public function apply(Element $root, Page $page): Element
    {
        $markdown = implode("\n\n", $this->filterContent(\Pam\Crawl\Html\Dom::outerHtml($root)));
        $container = ($root->ownerDocument ?? throw new \LogicException('Element has no owner document'))->createElement('div');
        $container->innerHTML = MarkdownHtml::render($markdown);
        return $container;
    }

    /** LLM Markdown for a page's cleaned HTML. */
    public function markdown(Page $page): string
    {
        return implode("\n\n", $this->filterContent($page->cleanedHtml));
    }

    /** @return list<string> Markdown blocks, one per processed chunk (crawl4ai filter_content) */
    public function filterContent(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $instruction = $this->instruction ?? '';
        $key = md5($html . $instruction);
        if (!$this->ignoreCache) {
            $cached = self::$memory[$key] ?? $this->readDisk($key);
            if ($cached !== null) {
                return self::$memory[$key] = $cached;
            }
        }
        $chunks = Merge::chunks([$html], $this->chunkTokenThreshold, (int) ($this->chunkTokenThreshold * $this->overlapRate), $this->wordTokenRate);
        $prompts = array_map(fn (string $chunk) => strtr(Prompts::PROMPT_FILTER_CONTENT, [
            '{HTML}' => Json::escape(Json::sanitizeHtml($chunk)),
            '{REQUEST}' => $this->instruction ?? self::DEFAULT_INSTRUCTION,
        ]), $chunks);
        $blocks = [];
        $usage = new TokenUsage();
        foreach ($this->client->chatMany($prompts, $this->options, $this->concurrency) as $result) {
            if ($result instanceof LlmException) {
                continue;
            }
            $usage = $usage->plus($result->usage);
            $content = Json::xml('content', $result->text);
            if ($content !== '') {
                $blocks[] = $content;
            }
        }
        $this->usage = $this->usage->plus($usage);
        if (count(self::$memory) >= self::MEMORY_CACHE) {
            array_shift(self::$memory);
        }
        self::$memory[$key] = $blocks;
        $this->writeDisk($key, $blocks, $usage);
        return $blocks;
    }

    /** @return list<string>|null */
    private function readDisk(string $key): ?array
    {
        if ($this->cacheDir === null || !is_file($file = $this->cacheDir . '/' . $key . '.json')) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) && isset($data['blocks']) && is_array($data['blocks']) ? Value::strings($data['blocks']) : null;
    }

    /** @param list<string> $blocks */
    private function writeDisk(string $key, array $blocks, TokenUsage $usage): void
    {
        if ($this->cacheDir === null || $blocks === []) {
            return;
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0o775, true) && !is_dir($this->cacheDir)) {
            return;
        }
        $tmp = $this->cacheDir . '/' . $key . '.json.' . getmypid();
        if (@file_put_contents($tmp, Json::encode(['blocks' => $blocks, 'usage' => $usage], false)) !== false) {
            @rename($tmp, $this->cacheDir . '/' . $key . '.json');
        }
    }
}
