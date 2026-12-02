# LLM features

[← Back to README](../README.md)

## LLM

`Pam\Crawl\Llm` talks to OpenAI-compatible APIs, Anthropic, Gemini and Ollama
(`provider: 'ollama/qwen2.5:7b'`): extraction, schema generation with validation,
learn-once extraction, tables and cited Q&A. For Ollama the client uses Ollama's native
`/api/chat` and sizes `num_ctx` to each prompt automatically; the OpenAI-compatible
endpoint silently truncates prompts to the server's default context. Verified live with
`qwen2.5:7b` on a GPU: LLM extraction returned 19/19 items, schema generation was valid
on the first pass, and Q&A answered with citations. Defaults come from
`CRAWL_LLM_PROVIDER` / `CRAWL_LLM_TOKEN` (or `crawl config set DEFAULT_LLM_PROVIDER ...`).

## Embeddings and semantic clustering

```php
use Pam\Crawl\Extract\CosineExtraction;
use Pam\Crawl\Llm\{Config, Embeddings};

$emb = new Embeddings(new Config('ollama/nomic-embed-text'));   // or 'openai/text-embedding-3-small', 'gemini/text-embedding-004'
[$a, $b] = $emb->embedMany(['cats purr', 'kittens meow']);    // batched, cached (bounded LRU)
echo Embeddings::cosine($a, $b);

// crawl4ai CosineStrategy: chunks -> embeddings -> hierarchical clustering (ward/average/complete)
$blocks = new CosineExtraction($emb, semanticFilter: 'pricing', maxDist: 0.2, linkageMethod: 'ward')
    ->extract(Crawl::url('https://example.com/pricing')->get());
// [['index' => 1, 'tags' => ['plan', 'seats', 'month'], 'content' => '...'], ...]
```

Clustering is a port of SciPy's `linkage` + `fcluster(criterion="distance")` (same labels
for the same distances). Tags are each cluster's most distinctive terms (crawl4ai uses a
Reuters topic classifier).

Adaptive crawling can measure coverage semantically, like crawl4ai's `EmbeddingStrategy`:
an LLM expands the query into variations, pages are embedded, links are ranked by how
much they close the remaining gaps, and the crawl stops on irrelevance or a validated plateau.

```php
use Pam\Crawl\Adaptive\{AdaptiveCrawler, Config};
use Pam\Crawl\Llm\Config as Llm;

$adaptive = new AdaptiveCrawler(new Config(strategy: 'embedding', maxPages: 15,
    embeddingLlmConfig: new Llm('ollama/nomic-embed-text'), queryLlmConfig: new Llm('ollama/qwen2.5:3b')));
$state = $adaptive->digest('https://docs.python.org/3/library/asyncio.html', 'task cancellation timeout');
echo $adaptive->confidence(), ' ', $state->metrics['stopped_reason'] ?? '';
```
