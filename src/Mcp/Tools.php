<?php

declare(strict_types=1);

namespace Pam\Crawl\Mcp;

use Pam\Crawl\Api\Integrations;
use Pam\Crawl\Api\Result;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\Value;

/**
 * MCP tool catalog and dispatch onto the shared Service.
 *
 * @phpstan-type ToolDef array{name: string, description: string, inputSchema: array{type: string, properties: array<string, mixed>, required: list<string>, additionalProperties: bool}, annotations: array{readOnlyHint: bool, openWorldHint: bool}}
 * @phpstan-type ToolResult array{content: list<array<string, mixed>>, isError?: bool, structuredContent?: array<string, mixed>}
 */
final class Tools
{
    public function __construct(private readonly Service $service)
    {
    }

    /** @return list<ToolDef> */
    public function list(): array
    {
        $url = ['type' => 'string', 'description' => 'Absolute http(s) URL'];
        $tools = [
            self::tool('md', 'Fetch a web page and return clean Markdown. f=fit (main content, default), raw (whole page), bm25 (sections relevant to q), pruning.', [
                'url' => $url,
                'f' => ['type' => 'string', 'enum' => ['fit', 'raw', 'bm25', 'pruning'] + (Integrations::llm() ? [4 => 'llm'] : []), 'default' => 'fit'],
                'q' => ['type' => 'string', 'description' => 'Query to focus the Markdown on (bm25/fit/llm)'],
            ], ['url'], readOnly: true),
            self::tool('html', 'Fetch a page and return its cleaned, schema-ready HTML (scripts, styles and boilerplate removed).', ['url' => $url], ['url'], readOnly: true),
            self::tool('crawl', 'Crawl one or more URLs (optionally a deep crawl of a site) and return Markdown per page.', [
                'urls' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 100],
                'output' => ['type' => 'string', 'enum' => ['fit', 'markdown', 'json'], 'default' => 'fit', 'description' => 'fit = main-content Markdown, markdown = full Markdown, json = full results'],
                'max_pages' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Enables a same-site deep crawl with this page budget'],
                'depth' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Deep crawl max depth'],
                'only' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Follow only URLs matching these globs'],
                'options' => ['type' => 'object', 'description' => 'Crawler options (see GET /schema), crawl4ai crawler_config keys accepted'],
            ], ['urls']),
            self::tool('links', 'List the links of a page, split into internal and external.', [
                'url' => $url,
                'internal_only' => ['type' => 'boolean', 'default' => false],
            ], ['url'], readOnly: true),
            self::tool('extract', 'Extract structured JSON from a page with a crawl4ai-style CSS/XPath schema ({baseSelector, fields:[{name, selector, type, attribute}]}).', [
                'url' => $url,
                'schema' => ['type' => 'object', 'description' => 'crawl4ai JsonCss/JsonXPath extraction schema'],
            ], ['url', 'schema'], readOnly: true),
            self::tool('seed', 'Discover URLs of a domain (sitemaps' . (Integrations::seeder() ? ', Common Crawl' : '') . ') without crawling them.', [
                'domain' => ['type' => 'string', 'description' => 'example.com or https://example.com'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'default' => 200],
                'pattern' => ['type' => 'string', 'description' => 'Glob filter, e.g. *\/blog\/*'],
            ], ['domain'], readOnly: true),
        ];
        // browser tools are always listed: without pushinbr/pam-crawl-browser they answer with an install hint (isError)
        $tools[] = self::tool('screenshot', 'Render a page in a headless browser and return a full-page PNG screenshot.', [
            'url' => $url,
            'screenshot_wait_for' => ['type' => 'number', 'minimum' => 0, 'maximum' => 30, 'default' => 2, 'description' => 'Seconds to wait after load before capturing'],
            'wait_for_images' => ['type' => 'boolean', 'default' => false],
        ], ['url'], readOnly: true);
        $tools[] = self::tool('pdf', 'Render a page in a headless browser and return it printed as a PDF document.', ['url' => $url], ['url'], readOnly: true);
        $tools[] = self::tool('execute_js', 'Load a page in a headless browser, run JavaScript snippets in order (each may return a value) and return their results plus the page Markdown.', [
            'url' => $url,
            'scripts' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 50, 'description' => 'JavaScript snippets, e.g. "return document.title"'],
        ], ['url', 'scripts']);
        if (!Integrations::schema()) {
            $tools = array_values(array_filter($tools, static fn (array $t): bool => $t['name'] !== 'extract'));
        }
        if (Integrations::llm()) {
            $tools[] = self::tool('ask', 'Answer a question about a web page using an LLM over its content.', [
                'url' => $url,
                'question' => ['type' => 'string'],
            ], ['url', 'question'], readOnly: true);
        }
        return $tools;
    }

    /**
     * @param array<mixed> $args decoded JSON-RPC arguments object
     * @return ToolResult
     */
    public function call(string $name, array $args): array
    {
        $known = array_column($this->list(), 'name');
        if (!in_array($name, $known, true)) {
            throw new InvalidParams("Unknown tool: {$name}");
        }
        foreach ($this->list() as $tool) {
            if ($tool['name'] === $name) {
                foreach ($tool['inputSchema']['required'] as $required) {
                    if (!isset($args[$required]) || $args[$required] === '') {
                        throw new InvalidParams("Missing required argument: {$required}");
                    }
                }
            }
        }
        $s = $this->service;
        return match ($name) {
            'md' => self::text($s->clip($s->markdown(self::s($args, 'url'), Value::text($args['f'] ?? 'fit'), isset($args['q']) ? Value::text($args['q']) : null))),
            'html' => self::text($s->clip($s->html(self::s($args, 'url')))),
            'links' => self::json($s->links(self::s($args, 'url'), (bool) ($args['internal_only'] ?? false))),
            'extract' => self::json(['data' => $s->extract(self::s($args, 'url'), is_array($args['schema']) ? Value::assoc($args['schema']) : throw new InvalidParams('schema must be an object'))]),
            'seed' => self::json(['urls' => array_column($s->seed(self::s($args, 'domain'), ['limit' => Value::toInt($args['limit'] ?? 200)] + (isset($args['pattern']) ? ['pattern' => Value::text($args['pattern'])] : [])), 'url')]),
            'ask' => self::text($s->ask(self::s($args, 'url'), self::s($args, 'question'))),
            'crawl' => $this->crawl($args),
            'screenshot' => $this->screenshot($args),
            'pdf' => $this->pdf($args),
            'execute_js' => $this->executeJs($args),
            default => throw new InvalidParams("Unknown tool: {$name}"),
        };
    }

    /**
     * @param array<mixed> $args
     * @return ToolResult
     */
    private function crawl(array $args): array
    {
        $urls = $this->service->validateUrls($args['urls'] ?? null);
        $options = is_array($args['options'] ?? null) ? Value::assoc($args['options']) : [];
        foreach (['max_pages', 'depth', 'only'] as $k) {
            if (isset($args[$k])) {
                $options[$k] = $args[$k];
            }
        }
        $output = Value::text($args['output'] ?? 'fit');
        $parts = [];
        $rows = [];
        foreach ($this->service->crawl($urls, $options) as $row) {
            if ($output === 'json') {
                $rows[] = $row;
                continue;
            }
            $markdown = $row['markdown'] ?? null;
            $md = is_array($markdown) ? Value::text($markdown[$output === 'markdown' ? 'raw_markdown' : 'fit_markdown'] ?? null) : '';
            $status = ($row['success'] ?? false) ? Value::text($row['status_code'] ?? null) : 'failed: ' . Value::text($row['error_message'] ?? null);
            $parts[] = '<!-- ' . Value::text($row['url'] ?? null) . ' (' . $status . ") -->\n" . $md;
        }
        if ($output === 'json') {
            return self::json(['results' => $rows]);
        }
        return self::text($this->service->clip(implode("\n\n---\n\n", $parts)));
    }

    /**
     * @param array<mixed> $args
     * @return ToolResult
     */
    private function screenshot(array $args): array
    {
        $wait = $args['screenshot_wait_for'] ?? 2;
        $shot = $this->service->screenshot(self::s($args, 'url'), is_int($wait) || is_float($wait) ? (float) $wait : 2.0, (bool) ($args['wait_for_images'] ?? false));
        return ['content' => [
            ['type' => 'image', 'data' => $shot['screenshot'], 'mimeType' => 'image/png'],
            ['type' => 'text', 'text' => 'Screenshot of ' . $shot['url']],
        ]];
    }

    /**
     * @param array<mixed> $args
     * @return ToolResult
     */
    private function pdf(array $args): array
    {
        $pdf = $this->service->pdf(self::s($args, 'url'));
        return ['content' => [
            ['type' => 'resource', 'resource' => ['uri' => $pdf['url'], 'mimeType' => 'application/pdf', 'blob' => $pdf['pdf']]],
            ['type' => 'text', 'text' => 'PDF of ' . $pdf['url'] . ' (' . (int) (strlen($pdf['pdf']) * 3 / 4) . ' bytes)'],
        ]];
    }

    /**
     * @param array<mixed> $args
     * @return ToolResult
     */
    private function executeJs(array $args): array
    {
        $scripts = $args['scripts'] ?? null;
        if (!is_array($scripts) || !array_is_list($scripts) || $scripts === []) {
            throw new InvalidParams('scripts must be a non-empty list of strings');
        }
        $list = [];
        foreach ($scripts as $script) {
            $list[] = is_string($script) && trim($script) !== '' ? $script : throw new InvalidParams('scripts must be a non-empty list of strings');
        }
        $row = $this->service->executeJs(self::s($args, 'url'), $list);
        $markdown = $row['markdown'] ?? null;
        return self::json([
            'url' => $row['url'] ?? null,
            'status_code' => $row['status_code'] ?? null,
            'js_execution_result' => $row['js_execution_result'] ?? null,
            'markdown' => $this->service->clip(is_array($markdown) ? Value::text($markdown['raw_markdown'] ?? null) : Value::text($markdown)),
        ]);
    }

    /** @param array<mixed> $args */
    private static function s(array $args, string $key): string
    {
        $v = $args[$key] ?? null;
        if (!is_string($v)) {
            throw new InvalidParams("{$key} must be a string");
        }
        return $v;
    }

    /** @return array{content: list<array<string, mixed>>} */
    private static function text(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{content: list<array<string, mixed>>, structuredContent: array<string, mixed>}
     */
    private static function json(array $data): array
    {
        $plain = Result::plain($data);
        return ['content' => [['type' => 'text', 'text' => Result::json($plain)]], 'structuredContent' => is_array($plain) ? Value::assoc($plain) : []];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return ToolDef
     */
    private static function tool(string $name, string $description, array $properties, array $required, bool $readOnly = false): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => $readOnly, 'openWorldHint' => true],
        ];
    }
}
