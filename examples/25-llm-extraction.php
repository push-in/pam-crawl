<?php

/**
 * 25 - LLM extraction into a typed DTO: the JSON Schema is derived from the class
 *      constructor, the page Markdown is chunked and sent to the model, and the JSON
 *      answer is hydrated back into objects (crawl4ai LLMExtractionStrategy).
 *
 * Run:      pam examples/25-llm-extraction.php
 *           LLM_PROVIDER=openai/gpt-4o-mini LLM_API_TOKEN=sk-... pam examples/25-llm-extraction.php
 * Needs:    an LLM. Default: a local Ollama with qwen2.5:7b (LLM_PROVIDER=ollama/qwen2.5:7b).
 *           Prints a one-line hint and exits 0 when the endpoint is unreachable.
 * Expected: the books on a catalogue page as Book objects, with token usage and time.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\LlmException;
use Pam\Crawl\Llm\LlmExtraction;

$llm = new Config(getenv('LLM_PROVIDER') ?: 'ollama/qwen2.5:7b', getenv('LLM_API_TOKEN') ?: null, temperature: 0.0);
if (!reachable($llm->baseUrl)) {
    exit("LLM endpoint {$llm->baseUrl} is unreachable: start Ollama (ollama serve; ollama pull qwen2.5:7b) or set LLM_PROVIDER and LLM_API_TOKEN.\n");
}

/** What we want from the page; descriptions come from the property names and types. */
final readonly class Book
{
    public function __construct(
        public string $title,
        public float $price,
        public string $currency,
        public bool $inStock,
    ) {
    }
}

$started = microtime(true);
$page = Crawl::url('https://books.toscrape.com/catalogue/category/books/poetry_23/index.html')
    ->target('ol.row')            // send only the product list to the model
    ->withoutImages()
    ->get();

$extraction = new LlmExtraction($llm, instruction: 'Extract every book in the list.', schema: Book::class);
try {
    $books = $extraction->extract($page);
} catch (LlmException $e) {
    exit("LLM call failed: {$e->getMessage()}\n");
}

foreach ($books as $book) {
    if ($book instanceof Book) {
        printf("%s %6.2f  %-12s %s\n", $book->currency, $book->price, $book->inStock ? 'in stock' : 'out of stock', mb_strimwidth($book->title, 0, 60, '...'));
    }
}
$usage = $extraction->usage;
printf("\n%d books with %s in %.1f s (%d requests, %d prompt + %d completion tokens)\n", count($books), $llm->provider,
    microtime(true) - $started, $usage->requests, $usage->promptTokens, $usage->completionTokens);

/** Any HTTP answer (even 404) means the server is up. */
function reachable(string $url): bool
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) > 0;
}
