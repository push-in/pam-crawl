<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Dom\Element;
use Dom\HTMLDocument;
use Pam\Crawl\Extract\Schema;
use Pam\Crawl\Page;

/**
 * crawl4ai generate_schema: an LLM writes a CSS/XPath extraction schema from sample HTML,
 * the schema is validated by running it on the page(s), and refined with structured
 * feedback (up to `maxRefinements` rounds) while results are empty or incomplete.
 *
 * With a cache directory the schema is stored per (domain, query/example, type, layout
 * hash): the LLM runs once per site template and later pages extract for free.
 *
 *   $schema = new SchemaGenerator($cfg, cacheDir: '/var/cache/schemas')
 *       ->generate($page, query: 'product cards: name, price, url');
 *   $rows = $schema->extract($otherPageSameLayout);
 *
 * @phpstan-type Validation array{success: bool, base_elements_found: int, total_fields: int, populated_fields: int, field_coverage: float, field_details: list<array{name: string, populated_count: int, total_count: int, sample_value: ?string}>, issues: list<string>, sample_base_html: string, top_level_structure: string}
 */
final class SchemaGenerator
{
    public const string HTML_EXAMPLE_DELIMITER = '=== HTML EXAMPLE {index} ===';

    public private(set) TokenUsage $usage;
    private readonly Client $client;

    /** @param array<string, mixed> $options extra Client::chat options */
    public function __construct(Client|Config $llm, public readonly ?string $cacheDir = null, private readonly array $options = [])
    {
        $this->client = Client::of($llm);
        $this->usage = new TokenUsage();
    }

    /**
     * @param Page|string|array<Page|string> $source page(s) or raw HTML sample(s)
     * @param string|array<string, mixed>|null $example target JSON object (one item)
     * @param list<string>|null $expectedFields fields that must be populated for success (default: example keys)
     */
    public function generate(
        Page|string|array $source,
        ?string $query = null,
        string|array|null $example = null,
        string $type = 'css',
        bool $validate = true,
        int $maxRefinements = 3,
        ?string $url = null,
        ?array $expectedFields = null,
    ): Schema {
        $type = strtoupper($type) === 'XPATH' ? 'XPATH' : 'CSS';
        $sources = is_array($source) ? array_values($source) : [$source];
        if ($sources === []) {
            throw new \InvalidArgumentException('No HTML to learn from');
        }
        $originals = array_map(static fn (Page|string $s) => $s instanceof Page ? $s->html : $s, $sources);
        $url ??= $sources[0] instanceof Page ? $sources[0]->finalUrl : null;
        $exampleJson = is_array($example) ? Json::encode($example) : $example;

        $cacheFile = $this->cacheFile($url, $query, $exampleJson, $type, $originals[0], $expectedFields);
        if ($cacheFile !== null && is_file($cacheFile)) {
            try {
                return Schema::fromJson((string) file_get_contents($cacheFile));
            } catch (\Throwable) {
                // corrupt cache entry: regenerate
            }
        }

        if (count($originals) === 1) {
            $html = HtmlPreprocessor::forSchema($originals[0], 2000, 500, 500_000);
        } else {
            $parts = [];
            foreach ($originals as $i => $original) {
                $parts[] = str_replace('{index}', (string) ($i + 1), self::HTML_EXAMPLE_DELIMITER) . "\n"
                    . HtmlPreprocessor::forSchema($original, 2000, 500, 500_000);
            }
            $html = implode("\n\n", $parts);
        }

        if ($validate && $expectedFields === null) {
            if ($exampleJson !== null) {
                $target = json_decode($exampleJson, true);
                if (is_array($target) && !array_is_list($target)) {
                    $expectedFields = array_map('strval', array_keys($target));
                }
            } elseif ($query !== null && $query !== '') {
                $inferred = $this->inferTarget($query, $html, $url);
                if ($inferred !== null) {
                    $expectedFields = array_map('strval', array_keys($inferred));
                    $exampleJson = Json::encode($inferred);
                }
            }
        }

        $prompt = self::prompt($html, $type, $query, $exampleJson);
        $messages = [['role' => 'user', 'content' => $prompt]];
        $previous = null;
        $last = null;
        $bestSchema = null;
        $bestScore = null;
        $maxAttempts = 1 + ($validate ? max(0, $maxRefinements) : 0);
        for ($attempt = 0; $attempt < $maxAttempts; ++$attempt) {
            $completion = $this->client->chat($messages, $this->options + ['json' => true]);
            $this->usage = $this->usage->plus($completion->usage);
            $raw = $completion->text;
            if (trim($raw) === '') {
                throw new LlmException('Failed to generate schema: LLM returned an empty response');
            }
            $data = Json::decode($raw);
            if (!is_array($data) || array_is_list($data)) {
                if (!$validate || $attempt >= $maxAttempts - 1) {
                    throw new LlmException('Failed to parse schema JSON: ' . mb_substr($raw, 0, 200));
                }
                $messages[] = ['role' => 'assistant', 'content' => $raw];
                $messages[] = ['role' => 'user', 'content' => "Your response was not valid JSON. Parse error: " . json_last_error_msg() . "\nPlease return ONLY valid JSON, nothing else."];
                continue;
            }
            $data = Value::map($data);
            $last = $data;
            if (!$validate) {
                break;
            }
            $best = null;
            foreach ($originals as $original) {
                $result = self::validate($data, $original, $type, $expectedFields);
                if ($best === null || $result['populated_fields'] > $best['populated_fields']) {
                    $best = $result;
                }
                if ($result['success']) {
                    break;
                }
            }
            // keep the best attempt, not merely the last one (models can regress while refining)
            $score = $best['populated_fields'] * 1000 + min(999, $best['base_elements_found']);
            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestSchema = $data;
            }
            if ($best['success'] || $attempt >= $maxAttempts - 1) {
                $last = $best['success'] ? $data : ($bestSchema ?? $data);
                break;
            }
            $current = Json::encode(self::sortKeys($data), false);
            $messages[] = ['role' => 'assistant', 'content' => $raw];
            $messages[] = ['role' => 'user', 'content' => self::feedback($best, $data, $attempt + 1, $current === $previous)];
            $previous = $current;
        }
        if ($last === null) {
            throw new LlmException('Failed to generate schema: no attempts succeeded');
        }
        if ($type === 'XPATH') {
            $last['type'] ??= 'xpath';
        }
        try {
            $schema = Schema::fromArray($last);
        } catch (\InvalidArgumentException $e) {
            throw new LlmException('The model could not produce a valid schema after ' . $maxAttempts . ' attempt(s): ' . $e->getMessage() . '. Try a larger model or pass an example.');
        }
        if ($cacheFile !== null) {
            self::store($cacheFile, $schema->toJson());
        }
        return $schema;
    }

    /** crawl4ai _build_schema_prompt (system + user content in one prompt). */
    public static function prompt(string $html, string $type = 'CSS', ?string $query = null, ?string $example = null): string
    {
        $template = strtoupper($type) === 'XPATH' ? Prompts::JSON_SCHEMA_BUILDER_XPATH : Prompts::JSON_SCHEMA_BUILDER;
        $system = "You specialize in generating special JSON schemas for web scraping. This schema uses CSS or XPATH selectors to present a repetitive pattern in crawled HTML, such as a product in a product list or a search result item in a list of search results. We use this JSON schema to pass to a language model along with the HTML content to extract structured data from the HTML. The language model uses the JSON schema to extract data from the HTML and retrieve values for fields in the JSON schema, following the schema.\n\n"
            . "Generating this HTML manually is not feasible, so you need to generate the JSON schema using the HTML content. The HTML copied from the crawled website is provided below, which we believe contains the repetitive pattern.\n\n"
            . "# Schema main keys:\n"
            . "- name: This is the name of the schema.\n"
            . "- baseSelector: This is the CSS or XPATH selector that identifies the base element that contains all the repetitive patterns.\n"
            . "- baseFields: This is a list of fields that you extract from the base element itself.\n"
            . "- fields: This is a list of fields that you extract from the children of the base element. {name, selector, type} based on the type, you may have extra keys such as \"attribute\" when the type is \"attribute\".\n\n"
            . "# Extra Context:\n"
            . "In this context, the following items may or may not be present:\n"
            . "- Example of target JSON object: This is a sample of the final JSON object that we hope to extract from the HTML using the schema you are generating.\n"
            . "- Extra Instructions: This is optional instructions to consider when generating the schema provided by the user.\n"
            . "- Query or explanation of target/goal data item: This is a description of what data we are trying to extract from the HTML. This explanation means we're not sure about the rigid schema of the structures we want, so we leave it to you to use your expertise to create the best and most comprehensive structures aimed at maximizing data extraction from this page. You must ensure that you do not pick up nuances that may exist on a particular page. The focus should be on the data we are extracting, and it must be valid, safe, and robust based on the given HTML.\n\n"
            . "# What if there is no example of target JSON object and also no extra instructions or even no explanation of target/goal data item?\n"
            . "In this scenario, use your best judgment to generate the schema. You need to examine the content of the page and understand the data it provides. If the page contains repetitive data, such as lists of items, products, jobs, places, books, or movies, focus on one single item that repeats. If the page is a detailed page about one product or item, create a schema to extract the entire structured data. At this stage, you must think and decide for yourself. Try to maximize the number of fields that you can extract from the HTML.\n\n"
            . "# What are the instructions and details for this schema generation?\n"
            . $template;
        $user = "\n                HTML to analyze:\n                ```html\n                $html\n                ```\n                ";
        if ($query !== null && $query !== '') {
            $user .= "\n\n## Query or explanation of target/goal data item:\n$query";
        }
        if ($example !== null && $example !== '') {
            $user .= "\n\n## Example of target JSON object:\n```json\n$example\n```";
        }
        $hasQuery = $query !== null && $query !== '';
        $hasExample = $example !== null && $example !== '';
        if ($hasQuery && !$hasExample) {
            $user .= 'IMPORTANT: To remind you, in this process, we are not providing a rigid example of the adjacent objects we seek. We rely on your understanding of the explanation provided in the above section. Make sure to grasp what we are looking for and, based on that, create the best schema..';
        } elseif (!$hasQuery && $hasExample) {
            $user .= 'IMPORTANT: Please remember that in this process, we provided a proper example of a target JSON object. Make sure to adhere to the structure and create a schema that exactly fits this example. If you find that some elements on the page do not match completely, vote for the majority.';
        } elseif (!$hasQuery) {
            $user .= 'IMPORTANT: Since we neither have a query nor an example, it is crucial to rely solely on the HTML content provided. Leverage your expertise to determine the schema based on the repetitive patterns observed in the content.';
        }
        $user .= "IMPORTANT:\n        0/ Ensure your schema remains reliable by avoiding selectors that appear to generate dynamically and are not dependable. You want a reliable schema, as it consistently returns the same data even after many page reloads.\n"
            . "        1/ DO NOT USE use base64 kind of classes, they are temporary and not reliable.\n"
            . "        2/ Every selector must refer to only one unique element. You should ensure your selector points to a single element and is unique to the place that contains the information. You have to use available techniques based on CSS or XPATH requested schema to make sure your selector is unique and also not fragile, meaning if we reload the page now or in the future, the selector should remain reliable.\n"
            . "        3/ Do not use Regex as much as possible.\n\n"
            . "        Analyze the HTML and generate a JSON schema that follows the specified format. Only output valid JSON schema, nothing else.\n        ";
        return $system . "\n\n" . $user;
    }

    /**
     * crawl4ai _validate_schema: runs the schema and reports coverage.
     *
     * @param array<string, mixed> $schema
     * @param list<string>|null $expectedFields strict mode when given
     * @return Validation
     */
    public static function validate(array $schema, string $html, string $type = 'CSS', ?array $expectedFields = null): array
    {
        $result = ['success' => false, 'base_elements_found' => 0, 'total_fields' => 0, 'populated_fields' => 0, 'field_coverage' => 0.0,
            'field_details' => [], 'issues' => [], 'sample_base_html' => '', 'top_level_structure' => ''];
        try {
            if (strtoupper($type) === 'XPATH') {
                $schema['type'] ??= 'xpath';
            }
            $compiled = Schema::fromArray($schema);
            $doc = HTMLDocument::createFromString($html === '' ? '<html></html>' : $html, LIBXML_NOERROR);
            $items = $compiled->extract($doc);
            $base = $compiled->baseElements($doc);
        } catch (\Throwable $e) {
            $result['issues'][] = 'Extraction crashed: ' . $e->getMessage();
            return $result;
        }
        $result['base_elements_found'] = count($base);
        if ($base !== [] && $base[0] instanceof Element) {
            $result['sample_base_html'] = mb_substr(\Pam\Crawl\Html\Dom::outerHtml($base[0]), 0, 2000);
        }
        if ($base === []) {
            $result['issues'][] = "baseSelector '" . Value::str($schema['baseSelector'] ?? '') . "' matched 0 elements";
            $result['top_level_structure'] = self::topLevelStructure($doc);
            return $result;
        }
        $names = array_map(static fn (array $f) => Value::str($f['name'] ?? ''), $compiled->fields);
        $result['total_fields'] = count($names);
        foreach ($names as $name) {
            $populated = 0;
            $sample = null;
            foreach ($items as $item) {
                $v = $item[$name] ?? null;
                if ($v !== null && $v !== '' && $v !== []) { // an always-empty list field is not populated
                    ++$populated;
                    $sample ??= mb_substr(is_scalar($v) ? (string) $v : Json::encode($v, false), 0, 120);
                }
            }
            $result['field_details'][] = ['name' => $name, 'populated_count' => $populated, 'total_count' => count($items), 'sample_value' => $sample];
        }
        $result['populated_fields'] = count(array_filter($result['field_details'], static fn ($d) => $d['populated_count'] > 0));
        if ($result['total_fields'] > 0) {
            $result['field_coverage'] = $result['populated_fields'] / $result['total_fields'];
        }
        if ($result['populated_fields'] === 0) {
            $result['issues'][] = 'All fields returned None/empty — selectors likely wrong';
        } else {
            $empty = array_map(static fn ($d) => $d['name'], array_filter($result['field_details'], static fn ($d) => $d['populated_count'] === 0));
            if ($empty !== []) {
                $result['issues'][] = 'Fields always empty: ' . implode(', ', $empty);
            }
        }
        if ($expectedFields) {
            $missing = array_values(array_diff($expectedFields, $names));
            if ($missing !== []) {
                $result['issues'][] = 'Expected fields missing from schema: ' . implode(', ', $missing);
            }
            $populatedNames = array_map(static fn ($d) => $d['name'], array_filter($result['field_details'], static fn ($d) => $d['populated_count'] > 0));
            $result['success'] = array_diff($expectedFields, $populatedNames) === [];
        } else {
            $result['success'] = $result['populated_fields'] > 0;
        }
        return $result;
    }

    /**
     * crawl4ai _build_feedback_message.
     * @param Validation $vr
     * @param array<string, mixed> $schema
     */
    public static function feedback(array $vr, array $schema, int $attempt, bool $repeated): string
    {
        $parts = ["## Schema Validation — Attempt $attempt"];
        if ($vr['base_elements_found'] === 0) {
            $parts[] = '**CRITICAL:** baseSelector `' . Value::str($schema['baseSelector'] ?? '') . '` matched **0 elements**. The schema cannot extract anything.';
            if ($vr['top_level_structure'] !== '') {
                $parts[] = "Here is the top-level HTML structure so you can pick a valid selector:\n```\n" . $vr['top_level_structure'] . "\n```";
            }
        } else {
            $parts[] = 'baseSelector matched **' . $vr['base_elements_found'] . '** element(s).';
        }
        if ($vr['field_details'] !== []) {
            $parts[] = "\n**Field coverage:** {$vr['populated_fields']}/{$vr['total_fields']} fields have data\n";
            $parts[] = '| Field | Populated | Sample |';
            $parts[] = '|-------|-----------|--------|';
            foreach ($vr['field_details'] as $fd) {
                $parts[] = '| ' . $fd['name'] . ' | ' . $fd['populated_count'] . '/' . $fd['total_count'] . ' | ' . ($fd['sample_value'] ?? '*(empty)*') . ' |';
            }
        }
        if ($vr['issues'] !== []) {
            $parts[] = "\n**Issues:**";
            foreach ($vr['issues'] as $issue) {
                $parts[] = '- ' . $issue;
            }
        }
        if ($vr['populated_fields'] === 0 && $vr['sample_base_html'] !== '') {
            $parts[] = "\nHere is the innerHTML of the first base element — use it to find correct child selectors:\n```html\n" . $vr['sample_base_html'] . "\n```";
        }
        if ($repeated) {
            $parts[] = "\n**WARNING:** You returned the exact same schema as before. You MUST change the selectors to fix the issues above.";
        }
        $parts[] = "\nPlease fix the schema and return ONLY valid JSON, nothing else.";
        return implode("\n", $parts);
    }

    /**
     * Cache key: (domain, query, example, type, expected fields, layout hash).
     * @param list<string>|null $expectedFields
     */
    public static function cacheKey(?string $url, ?string $query, ?string $example, string $type, string $html, ?array $expectedFields = null): string
    {
        $host = $url !== null ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        $host = (string) preg_replace('/^www\./', '', $host);
        return hash('xxh128', Json::encode([$host, $query, $example, strtoupper($type), $expectedFields, Structure::hash($html)], false));
    }

    /** @return array<string, mixed>|null crawl4ai _infer_target_json */
    private function inferTarget(string $query, string $html, ?string $url): ?array
    {
        $prompt = "You are given a data extraction request and a snippet of HTML from a webpage.\n"
            . "Your job is to produce a single example JSON object representing ONE item that the user wants to extract.\n\n"
            . "Rules:\n"
            . "- Return ONLY a valid JSON object — one flat object, NOT wrapped in an array or outer key.\n"
            . "- The object represents a single repeated item (e.g., one product, one article, one row).\n"
            . "- Use clean snake_case field names matching the user's description.\n"
            . "- If the item has nested repeated sub-items, represent those as an array with one example inside.\n"
            . "- Fill values with realistic examples from the HTML so the meaning is clear.\n\n"
            . "Example — if the request is \"extract product name, price, and reviews\":\n"
            . '{"name": "Widget Pro", "price": "$29.99", "reviews": [{"author": "Jane", "text": "Great product"}]}' . "\n\n"
            . ($url !== null ? "URL: $url\n" : '')
            . "Extraction request: $query\n\n"
            . "HTML snippet:\n```html\n" . mb_substr($html, 0, 2000) . "\n```\n\n"
            . 'Return ONLY the JSON object for ONE item:';
        try {
            $completion = $this->client->chat($prompt, $this->options + ['json' => true]);
            $this->usage = $this->usage->plus($completion->usage);
            $data = $completion->json();
            return is_array($data) && $data !== [] && !array_is_list($data) ? Value::map($data) : null;
        } catch (LlmException) {
            return null;
        }
    }

    /** @param list<string>|null $expected */
    private function cacheFile(?string $url, ?string $query, ?string $example, string $type, string $html, ?array $expected): ?string
    {
        if ($this->cacheDir === null) {
            return null;
        }
        return rtrim($this->cacheDir, '/') . '/schema-' . self::cacheKey($url, $query, $example, $type, $html, $expected) . '.json';
    }

    private static function store(string $file, string $json): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }

    private static function topLevelStructure(HTMLDocument $doc, int $maxDepth = 3): string
    {
        $root = $doc->body ?? $doc->documentElement;
        if ($root === null) {
            return '';
        }
        $lines = [];
        $walk = static function (Element $el, int $depth) use (&$walk, &$lines, $maxDepth): void {
            if ($depth > $maxDepth || count($lines) >= 60) {
                return;
            }
            $classes = preg_split('/\s+/', trim((string) $el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $id = $el->getAttribute('id');
            $lines[] = str_repeat('  ', $depth) . '<' . $el->localName . ($id ? '#' . $id : '') . ($classes ? '.' . implode('.', $classes) : '') . '>';
            for ($c = $el->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
                $walk($c, $depth + 1);
            }
        };
        $walk($root, 0);
        return implode("\n", array_slice($lines, 0, 60));
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        return array_map(self::sortKeys(...), $value);
    }
}
