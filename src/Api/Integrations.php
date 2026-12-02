<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

use Pam\Crawl\Extract\Schema;
use Pam\Crawl\Llm\Ask;
use Pam\Crawl\Llm\Config as LlmConfig;
use Pam\Crawl\Llm\LlmContentFilter;
use Pam\Crawl\Llm\LlmExtraction;
use Pam\Crawl\Options;
use Pam\Crawl\Page;
use Pam\Crawl\Seed\DomainMapper;
use Pam\Crawl\Seed\Sitemap;
use Pam\Crawl\Seed\UrlSeeder;

/**
 * Bridges to optional modules (LLM, declarative schemas, URL seeding, domain
 * mapping). Each is detected with class_exists() so the CLI, server and MCP
 * keep working in a build without them.
 *
 * LLM settings come from the environment (crawl4ai names):
 *   LLM_PROVIDER     "openai/gpt-4o-mini", "anthropic/...", "ollama/llama3"...
 *   LLM_API_TOKEN    literal token or "env:VAR" (default: the vendor's usual env var)
 *   LLM_BASE_URL     OpenAI-compatible endpoint override
 */
final class Integrations
{
    public static function llm(): bool
    {
        return self::has(Ask::class) && self::has(LlmConfig::class);
    }

    public static function schema(): bool
    {
        return self::has(Schema::class);
    }

    public static function seeder(): bool
    {
        return self::has(UrlSeeder::class);
    }

    public static function mapper(): bool
    {
        return self::has(DomainMapper::class);
    }

    /** The browser plugin (pushinbr/pam-crawl-browser) that renders JavaScript, screenshots and PDFs. */
    public static function browser(): bool
    {
        return self::has('Pam\\Crawl\\Browser\\BrowserRenderer');
    }

    /** @return array<string, bool> */
    public static function features(): array
    {
        return ['llm' => self::llm(), 'schema' => self::schema(), 'seeder' => self::seeder(), 'mapper' => self::mapper(), 'browser' => self::browser()];
    }

    public static function llmConfig(): LlmConfig
    {
        self::require(self::llm(), 'LLM support (Pam\\Crawl\\Llm)');
        $env = static fn (string ...$names): ?string => array_reduce($names, static fn (?string $carry, string $n): ?string => $carry ?? (($v = getenv($n)) !== false && $v !== '' ? $v : null));
        return new LlmConfig(
            provider: $env('CRAWL_LLM_PROVIDER', 'LLM_PROVIDER') ?? 'openai/gpt-4o-mini',
            apiToken: $env('CRAWL_LLM_TOKEN', 'LLM_API_TOKEN'),
            baseUrl: $env('CRAWL_LLM_BASE_URL', 'LLM_BASE_URL'),
        );
    }

    /** Answers a question about a page (BM25-selected passages, cited answer). */
    public static function ask(Page $page, string $question): string
    {
        return (string) new Ask(self::llmConfig())->ask($page, $question);
    }

    /**
     * LLM extraction (crwl -j / -e type llm): instruction and/or JSON schema.
     * @param array<string, mixed>|null $schema
     * @return array<mixed>
     */
    public static function llmExtract(Page $page, string $instruction, ?array $schema = null): array
    {
        self::require(self::llm() && self::has(LlmExtraction::class), 'LLM extraction (Pam\\Crawl\\Llm\\LlmExtraction)');
        $extraction = $schema !== null
            ? new LlmExtraction(self::llmConfig(), instruction: $instruction !== '' ? $instruction : null, schema: $schema)
            : new LlmExtraction(self::llmConfig(), instruction: $instruction !== '' ? $instruction : null, type: $instruction !== '' ? 'schema' : 'block');
        return $extraction->extract($page);
    }

    /** /md?f=llm: LLM-filtered Markdown. */
    public static function llmMarkdown(Page $page, ?string $query): string
    {
        self::require(self::llm() && self::has(LlmContentFilter::class), 'LLM filtering (Pam\\Crawl\\Llm\\LlmContentFilter)');
        $instruction = $query !== null && $query !== '' ? "Keep only the content relevant to: {$query}" : null;
        return new LlmContentFilter(self::llmConfig(), $instruction)->markdown($page);
    }

    /**
     * crawl4ai JsonCssExtractionStrategy / JsonXPathExtractionStrategy schema.
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    public static function schemaExtract(Page $page, array $schema): array
    {
        self::require(self::schema(), 'schema extraction (Pam\\Crawl\\Extract\\Schema)');
        return Schema::fromArray($schema)->extract($page);
    }

    /**
     * URL discovery for a domain: UrlSeeder when present, sitemap.xml otherwise.
     * @param array<string, mixed> $options limit, pattern, source(s), query, score_threshold, extract_head, live_check, cache_dir
     * @return list<array<string, mixed>>
     */
    public static function seed(string $domain, array $options, Options $crawl): array
    {
        $limit = max(1, Value::toInt($options['limit'] ?? $options['max_urls'] ?? 1000));
        $pattern = isset($options['pattern']) && $options['pattern'] !== '' ? Value::text($options['pattern']) : null;
        if (self::seeder()) {
            $host = (string) (parse_url(str_contains($domain, '://') ? $domain : 'https://' . $domain, PHP_URL_HOST) ?: $domain);
            $seeder = UrlSeeder::for($host, $crawl)->limit($limit)->sources(Value::text($options['source'] ?? $options['sources'] ?? 'sitemap'));
            if ($pattern !== null) {
                $seeder = $seeder->pattern($pattern);
            }
            if (isset($options['query']) && $options['query'] !== '') {
                $seeder = $seeder->query(Value::text($options['query']));
            }
            if (isset($options['score_threshold'])) {
                $seeder = $seeder->scoreThreshold(Value::float($options['score_threshold'], 'score_threshold'));
            }
            if (Value::bool($options['extract_head'] ?? false)) {
                $seeder = $seeder->extractHead();
            }
            if (Value::bool($options['live_check'] ?? false)) {
                $seeder = $seeder->liveCheck();
            }
            if (array_key_exists('cache_dir', $options)) {
                $seeder = $seeder->cache($options['cache_dir'] === null ? false : Value::text($options['cache_dir']));
            }
            $out = [];
            foreach ($seeder->urls() as $seed) {
                $out[] = $seed->toArray();
                if (count($out) >= $limit) {
                    break;
                }
            }
            return $out;
        }
        $site = str_contains($domain, '://') ? $domain : 'https://' . $domain;
        $out = [];
        foreach (Sitemap::entries($site, $crawl, limit: $pattern === null ? $limit : $limit * 20) as $entry) {
            if ($pattern !== null && !fnmatch($pattern, $entry['loc'])) {
                continue;
            }
            $out[] = ['url' => $entry['loc'], 'lastmod' => $entry['lastmod'] ?? null, 'source' => 'sitemap'];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Whole-domain URL map (DomainMapper): sitemap, Common Crawl, Wayback, crt.sh, probes...
     * @param array<string, mixed> $options sources, limit, query, subdomains
     * @return list<array<string, mixed>>
     */
    public static function map(string $domain, array $options, Options $crawl): array
    {
        self::require(self::mapper(), 'domain mapping (Pam\\Crawl\\Seed\\DomainMapper)');
        $host = (string) (parse_url(str_contains($domain, '://') ? $domain : 'https://' . $domain, PHP_URL_HOST) ?: $domain);
        $mapper = DomainMapper::for($host, $crawl);
        if (isset($options['sources']) && $options['sources'] !== '') {
            $mapper = $mapper->sources(Value::text($options['sources']));
        }
        if (isset($options['limit'])) {
            $mapper = $mapper->limit(max(1, Value::toInt($options['limit'])));
        }
        if (isset($options['query']) && $options['query'] !== '') {
            $mapper = $mapper->query(Value::text($options['query']));
        }
        if (Value::bool($options['subdomains'] ?? false)) {
            $mapper = $mapper->includeSubdomains();
        }
        return array_map(static fn ($seed): array => $seed->toArray(), $mapper->scan());
    }

    /** class_exists() that treats a broken/partial module as absent. */
    private static function has(string $class): bool
    {
        try {
            return class_exists($class);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function require(bool $present, string $what): void
    {
        if (!$present) {
            throw new Unavailable("{$what} is not installed in this build.");
        }
    }
}
