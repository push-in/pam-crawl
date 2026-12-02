# Coming from crawl4ai

[← Back to README](../README.md)

| crawl4ai | pam-crawl |
| --- | --- |
| `AsyncWebCrawler().arun(url)` | `Crawl::url($url)->get()` |
| `arun_many(urls, config)` | `Crawl::urls($urls)->stream()` |
| `result.markdown.raw_markdown` / `.fit_markdown` | `$page->markdown->raw` / `$page->content->raw` |
| `BM25ContentFilter(user_query=q)` | `$page->markdown(focus: $q)` or `->filter(new Bm25Filter($q))` |
| `PruningContentFilter()` | `->filter(new PruningFilter())` |
| `css_selector` / `target_elements` / `excluded_tags` | `->selector()` / `->target()` / `->excludeTags()` |
| `BFSDeepCrawlStrategy(max_depth, max_pages)` | `Crawl::site($url)->depth(3)->limit(100)` |
| `BestFirstCrawlingStrategy(url_scorer=KeywordRelevanceScorer)` | `->prioritize(Score::keywords('a', 'b'))` |
| `URLPatternFilter` / `DomainFilter` | `->only('/docs/*')` / `->filterUrls(Filter::domains([...]))` |
| `CacheMode.ENABLED` / `BYPASS` | `->cache()` / `->cacheMode(CacheMode::Bypass)` |
| `JsonCssExtractionStrategy(schema)` | `Schema::fromArray($schema)->extract($page)` |
| Pydantic model + `LLMExtractionStrategy` | `#[Css]`/`#[JsonLd]` DTOs, or `LlmExtraction` |
| `AsyncUrlSeeder` / `DomainMapper` | `UrlSeeder::for($domain)` / `DomainMapper::for($domain)` |
| `CosineStrategy(semantic_filter, linkage_method="ward")` | `new CosineExtraction($embeddings, semanticFilter: ..., linkageMethod: 'ward')` |
| `AdaptiveConfig(strategy="embedding")` | `new Adaptive\Config(strategy: 'embedding', ...)` |
| `get_text_embeddings(texts, llm_config)` | `(new Llm\Embeddings($config))->embedMany($texts)` |
| `c4a_compile(script)` / `C4A_SCRIPT` | `Script\C4a::compile($script)` / `->script($c4a)` |
| `CrawlerHub.get("name")` | `Hub::get('name')` |
| `crwl URL -o markdown` | `pam crawl URL -o markdown` |
| `crwl config list\|get\|set`, `crwl examples` | `pam crawl config list\|get\|set`, `pam crawl examples` |
| `crwl browser start\|stop\|status\|view\|restart`, `crwl cdp` | same commands (browser plugin) |
| `crwl profiles create\|list\|delete`, `crwl shrink`, `crwl URL -p profile` | same commands, `pam crawl URL --profile NAME` |
| Docker server on `:11235` (`/playground`, `/dashboard`) | `pam crawl serve` or the Docker image (same port and endpoints) |
| `/mcp/sse`, `/mcp/messages/` | the same endpoints, `POST /mcp`, or `pam crawl mcp` (stdio); no `/mcp/ws` |

The core is browserless: JavaScript execution, screenshots, PDFs and C4A-Script need
the optional `pushinbr/pam-crawl-browser` plugin (without it `js_code`, `wait_for`,
`screenshot`... are ignored by the API). Client-rendered pages are flagged (`$page->isShell`); their data is often still available through
`$page->embedded`, and `->fallback(fn (string $url) => ...)` can hand them to any
renderer you run elsewhere.
