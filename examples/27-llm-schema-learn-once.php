<?php

/**
 * 27 - Learn once, extract for free: the LLM writes a CSS extraction schema from one
 *      page (validated against the page and refined if fields come back empty), then
 *      every page with the same layout is extracted with plain selectors, no LLM.
 *
 * Run:      pam examples/27-llm-schema-learn-once.php
 * Needs:    an LLM (LLM_PROVIDER, default ollama/qwen2.5:7b; LLM_API_TOKEN for hosted APIs).
 *           Prints a one-line hint and exits 0 when the endpoint is unreachable.
 * Expected: the generated schema (JSON), then quotes from pages 2-4 extracted with it
 *           (0 LLM calls); the schema is cached, so a second run makes no LLM call at all.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\LlmException;
use Pam\Crawl\Llm\SchemaGenerator;

$llm = new Config(getenv('LLM_PROVIDER') ?: 'ollama/qwen2.5:7b', getenv('LLM_API_TOKEN') ?: null, temperature: 0.0);
if (!reachable($llm->baseUrl)) {
    exit("LLM endpoint {$llm->baseUrl} is unreachable: start Ollama (ollama serve; ollama pull qwen2.5:7b) or set LLM_PROVIDER and LLM_API_TOKEN.\n");
}

$started = microtime(true);
$generator = new SchemaGenerator($llm, cacheDir: sys_get_temp_dir().'/pam-crawl-example-27');

// 1) One LLM pass (plus refinements if validation fails) on a sample page
try {
    $schema = $generator->generate(
        Crawl::url('https://quotes.toscrape.com/page/1/')->get(),
        query: 'each quote: text, author name and the link to the author page',
        example: ['text' => '“A quote.”', 'author' => 'Some Author', 'author_url' => '/author/Some-Author'],
    );
} catch (LlmException $e) {
    exit("LLM call failed: {$e->getMessage()}\n");
}
printf("schema ready in %.1f s with %d LLM request(s) (0 when cached):\n%s\n\n", microtime(true) - $started, $generator->usage->requests, $schema->toJson());

// 2) The same layout elsewhere: plain CSS, no LLM
$started = microtime(true);
$total = 0;
foreach (Crawl::urls(['https://quotes.toscrape.com/page/2/', 'https://quotes.toscrape.com/page/3/', 'https://quotes.toscrape.com/page/4/'])->stream() as $page) {
    $rows = $schema->extract($page);
    $total += count($rows);
    $first = $rows[0] ?? [];
    printf("%-38s %2d quotes  first: %s — %s (%s)\n", $page->url, count($rows), mb_strimwidth((string) ($first['text'] ?? '-'), 0, 30, '...'),
        $first['author'] ?? '-', $first['author_url'] ?? '-');
}
printf("\n%d quotes from 3 pages in %.2f s, 0 LLM calls\n", $total, microtime(true) - $started);

// Typed variant: Learn::extract($page, Quote::class, $llm, $cacheDir) learns selectors for a DTO
// without attributes and hydrates objects; later pages reuse the cached schema.

/** Any HTTP answer (even 404) means the server is up. */
function reachable(string $url): bool
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) > 0;
}
