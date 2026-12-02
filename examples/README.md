# PAM Crawl examples

Numbered, self-contained scripts that run as they are. Each one starts with a short
comment: what it shows, how to run it and what it prints. They crawl only public,
scraping-friendly targets (example.com, books.toscrape.com, quotes.toscrape.com,
httpbin.org, single Wikipedia articles, a few docs.python.org / php.net pages,
wordpress.org/news, rfc-editor.org, one api.github.com call) with small limits.

## Run

From a clone of this repository:

```bash
pam composer install
pam examples/01-markdown.php
pam composer examples              # list all examples with their one-line summary
```

From your own project (`pam composer require pushinbr/pam-crawl`):

```bash
pam vendor/pushinbr/pam-crawl/examples/01-markdown.php
```

Both layouts work because every script loads `../vendor/autoload.php` when it exists
and the project's `vendor/autoload.php` otherwise. Plain PHP 8.5 works too
(`php examples/01-markdown.php`). Temporary files (caches, exports, downloads) go to
`sys_get_temp_dir()`.

## Examples

| File | What it shows | Needs |
| --- | --- | --- |
| [01-markdown.php](01-markdown.php) | One page to Markdown: raw, fit (main content) and citations | network |
| [02-many-urls.php](02-many-urls.php) | `Crawl::urls()` streamed in completion order, per-host concurrency, `Stats` | network |
| [03-deep-crawl.php](03-deep-crawl.php) | `Crawl::site()` with `only()`, `depth()`, `limit()`, robots.txt (15 pages) | network |
| [04-best-first.php](04-best-first.php) | Best-first frontier with `Score::keywords()` + `Score::depth()` (10 pages) | network |
| [05-typed-dto.php](05-typed-dto.php) | Attribute DTOs: `#[Item]`, `#[Css]` fallback chains, `#[Money]`, `#[Regex]`, `#[Absolute]` | network |
| [06-json-schema.php](06-json-schema.php) | crawl4ai JSON CSS schema (nested list, absolute URLs), schema as a PHP class | network |
| [07-bm25-focus.php](07-bm25-focus.php) | Query-focused Markdown (BM25) vs pruning filter vs full page | network |
| [08-page-data.php](08-page-data.php) | Metadata, internal/external links, scored images, tables, JSON-LD | network |
| [09-http-cache.php](09-http-cache.php) | SQLite HTTP cache: network, cache hit, revalidation, bypass | network, ext-pdo_sqlite |
| [10-hydration-and-api.php](10-hydration-and-api.php) | Hydration data (`$page->embedded`, `#[Embedded]`) and `$page->api()` discovery | network |
| [11-url-seeder.php](11-url-seeder.php) | `UrlSeeder`: sitemap URLs ranked by BM25 over their `<head>` | network |
| [12-domain-mapper.php](12-domain-mapper.php) | `DomainMapper`: robots.txt, homepage links and probed paths, merged | network |
| [13-adaptive.php](13-adaptive.php) | `AdaptiveCrawler`: crawl until a question is covered (statistical strategy) | network |
| [14-parallel-workers.php](14-parallel-workers.php) | `->workers(4)->map()` across processes (20 pages) | network, ext-pcntl (optional) |
| [15-pdf.php](15-pdf.php) | Download a PDF, read info, text and links | network |
| [16-feeds-and-json.php](16-feeds-and-json.php) | RSS feed items (`$page->feed`) and JSON bodies (`$page->json`) | network |
| [17-watch-changes.php](17-watch-changes.php) | `Watch\Watcher`: two checks, unchanged vs changed with a diff | network, ext-pdo_sqlite |
| [18-export.php](18-export.php) | Streaming JSONL hook and CSV of extracted DTOs | network |
| [19-regex-extraction.php](19-regex-extraction.php) | `RegexExtractor`: built-in patterns (email, URL, dates) and a custom one | network |
| [20-cookie-session.php](20-cookie-session.php) | `session()` cookie jar across requests and runs, static `cookies()` | network |
| [21-per-url-rules.php](21-per-url-rules.php) | `when()`: different content options per URL pattern in one crawl | network |
| [22-dedupe.php](22-dedupe.php) | `dedupeContent()`: SimHash near-duplicate skipping | network |
| [23-hub-article.php](23-hub-article.php) | Crawler Hub: built-in `article` crawler and a custom `#[AsCrawler]` | network |
| [24-c4a-script.php](24-c4a-script.php) | C4A-Script compiled to JavaScript, compiler errors with suggestions | nothing |
| [25-llm-extraction.php](25-llm-extraction.php) | `LlmExtraction` into a typed DTO | network, LLM |
| [26-llm-qa.php](26-llm-qa.php) | `Ask`: answers grounded in numbered passages, with citations | network, LLM |
| [27-llm-schema-learn-once.php](27-llm-schema-learn-once.php) | `SchemaGenerator`: LLM writes a CSS schema once, then LLM-free extraction | network, LLM |
| [28-cosine-clustering.php](28-cosine-clustering.php) | `Embeddings` + `CosineExtraction`: semantic clusters with tags | network, embeddings |
| [server/](server/README.md) | Running the HTTP API and sample `curl` requests | network |
| [mcp/](mcp/README.md) | MCP client configurations (stdio and HTTP) and a stdio session | network |

Every example finishes in a few seconds; the LLM ones depend on the model
(about 5-30 s on a local 7B model with a GPU).

## LLM and embedding examples (25-28)

They read these environment variables:

| Variable | Default | Used by |
| --- | --- | --- |
| `LLM_PROVIDER` | `ollama/qwen2.5:7b` | 25, 26, 27 |
| `EMBED_PROVIDER` | `ollama/nomic-embed-text` | 28 |
| `LLM_API_TOKEN` | none (Ollama needs no key) | all four, for hosted providers |

```bash
ollama pull qwen2.5:7b && ollama pull nomic-embed-text   # local, default
pam examples/25-llm-extraction.php

LLM_PROVIDER=openai/gpt-4o-mini LLM_API_TOKEN=sk-... pam examples/26-llm-qa.php
EMBED_PROVIDER=openai/text-embedding-3-small LLM_API_TOKEN=sk-... pam examples/28-cosine-clustering.php
```

Providers follow crawl4ai / LiteLLM names (`openai/...`, `anthropic/...`,
`gemini/...`, `groq/...`, `openrouter/...`, `ollama/...`, `lmstudio/...`, `vllm/...`).
When the endpoint cannot be reached, the script prints a one-line hint and exits 0.

## JavaScript rendering

Pages that need a browser (screenshots, PDFs, `js()`, infinite scroll, logins in a
tab, C4A-Script execution) are covered by the examples of the browser plugin,
[pushinbr/pam-crawl-browser](https://github.com/push-in/pam-crawl-browser/tree/main/examples).
