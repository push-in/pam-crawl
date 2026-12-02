<?php

/**
 * 28 - Semantic clustering with embeddings (crawl4ai CosineStrategy): page chunks are
 *      embedded, optionally filtered by similarity to a topic, and grouped by
 *      hierarchical clustering; each cluster gets its most distinctive terms as tags.
 *
 * Run:      pam examples/28-cosine-clustering.php
 * Needs:    an embedding model (EMBED_PROVIDER, default ollama/nomic-embed-text;
 *           LLM_API_TOKEN for hosted APIs). Prints a one-line hint and exits 0 when the
 *           endpoint is unreachable.
 * Expected: a similarity check between sentences, then the first clusters of the Wikipedia
 *           "Web crawler" article (chunks kept by a topic filter), each with its tags.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\CosineExtraction;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Llm\LlmException;

$config = new Config(getenv('EMBED_PROVIDER') ?: 'ollama/nomic-embed-text', getenv('LLM_API_TOKEN') ?: null);
if (!reachable($config->baseUrl)) {
    exit("Embedding endpoint {$config->baseUrl} is unreachable: start Ollama (ollama serve; ollama pull nomic-embed-text) or set EMBED_PROVIDER and LLM_API_TOKEN.\n");
}
$embeddings = new Embeddings($config);
$started = microtime(true);

try {
    [$a, $b, $c] = $embeddings->embedMany(['crawlers should wait between requests to one server', 'polite bots throttle their request rate', 'the recipe needs two eggs']);
    printf("cosine(similar) %.2f   cosine(unrelated) %.2f\n\n", Embeddings::cosine($a, $b), Embeddings::cosine($a, $c));

    // main content only, without link and image noise
    $page = Crawl::url('https://en.wikipedia.org/wiki/Web_crawler')->withoutLinks()->withoutImages()->get();
    $clusters = (new CosineExtraction(
        $embeddings,
        semanticFilter: 'crawler politeness, request rate limits and robots.txt',
        wordCountThreshold: 20,   // ignore tiny chunks
        maxDist: 0.2,
        linkageMethod: 'ward',
        topK: 3,                  // tags per cluster
        input: 'fit_markdown',
    ))->extract($page);
} catch (LlmException $e) {
    exit("Embedding call failed: {$e->getMessage()}\n");
}

foreach (array_slice($clusters, 0, 6) as $cluster) {
    printf("cluster %-3d [%s]\n   %s\n", $cluster['index'], implode(', ', $cluster['tags']),
        mb_strimwidth(preg_replace('/\s+/', ' ', $cluster['content']) ?? '', 0, 110, '...'));
}
printf("\n%d clusters, %d texts embedded (cached in memory), %.1f s with %s\n", count($clusters), $embeddings->cached(), microtime(true) - $started, $config->provider);

/** Any HTTP answer (even 404) means the server is up. */
function reachable(string $url): bool
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) > 0;
}
