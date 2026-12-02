<?php

/**
 * 26 - Question answering over a page with citations: the Markdown is split into
 *      passages, the BM25 top passages are numbered and sent as context, and the model
 *      answers citing them as ⟨n⟩.
 *
 * Run:      pam examples/26-llm-qa.php
 *           pam examples/26-llm-qa.php "your question"
 * Needs:    an LLM (LLM_PROVIDER, default ollama/qwen2.5:7b; LLM_API_TOKEN for hosted APIs).
 *           Prints a one-line hint and exits 0 when the endpoint is unreachable.
 * Expected: an answer about crawler politeness with ⟨n⟩ markers, and the cited passages.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Llm\Ask;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\LlmException;

$llm = new Config(getenv('LLM_PROVIDER') ?: 'ollama/qwen2.5:7b', getenv('LLM_API_TOKEN') ?: null, temperature: 0.0);
if (!reachable($llm->baseUrl)) {
    exit("LLM endpoint {$llm->baseUrl} is unreachable: start Ollama (ollama serve; ollama pull qwen2.5:7b) or set LLM_PROVIDER and LLM_API_TOKEN.\n");
}

$question = $argv[1] ?? 'How does a crawler avoid overloading the web servers it visits?';
$started = microtime(true);
$page = Crawl::url('https://en.wikipedia.org/wiki/Web_crawler')->get();

try {
    $answer = (new Ask($llm, topK: 5, passageWords: 120))->ask($page, $question);
} catch (LlmException $e) {
    exit("LLM call failed: {$e->getMessage()}\n");
}

echo "Q: {$question}\n\nA: ", wordwrap($answer->text, 100), "\n\n";
foreach ($answer->citations as $c) {
    printf("⟨%d⟩ %s\n", $c['n'], mb_strimwidth(preg_replace('/\s+/', ' ', $c['text']) ?? '', 0, 140, '...'));
}
printf("\n%d passages sent, %d cited, %d tokens, %.1f s with %s\n", count($answer->context), count($answer->citations),
    $answer->usage->totalTokens, microtime(true) - $started, $llm->provider);

/** Any HTTP answer (even 404) means the server is up. */
function reachable(string $url): bool
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) > 0;
}
