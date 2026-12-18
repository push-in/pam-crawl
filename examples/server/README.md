# HTTP API server

The package ships a crawl4ai-compatible HTTP API (same port, request and response
shapes) with a playground and a live dashboard.

## Start it

```bash
# from this repository
pam bin/crawl serve --port 11235

# from a project that requires pushinbr/pam-crawl
pam vendor/bin/crawl serve --port 11235                       # one worker
pam vendor/bin/crawl serve --workers 4 --token secret         # PAM cluster, bearer auth
php -S 127.0.0.1:11235 vendor/pushinbr/pam-crawl/server.php   # plain PHP, development only
```

It listens on `127.0.0.1` by default (`--host 0.0.0.0 --token secret` to expose it; see
[requests from web pages](../../docs/server.md#requests-from-web-pages)). Open
<http://127.0.0.1:11235/playground> to build requests interactively and
<http://127.0.0.1:11235/dashboard> for live statistics. Stop it with Ctrl-C.

With `--token secret` (or `CRAWL_API_TOKEN=secret`) add
`-H 'Authorization: Bearer secret'` to every request below.

## Requests

```bash
B=http://127.0.0.1:11235

# health and version
curl -s $B/health

# one page to Markdown: f = fit (main content) | raw | bm25 (with q) | pruning | llm
curl -s -X POST $B/md -H 'content-type: application/json' \
  -d '{"url": "https://example.com", "f": "fit"}'

curl -s -X POST $B/md -H 'content-type: application/json' \
  -d '{"url": "https://docs.python.org/3/library/asyncio-task.html", "f": "bm25", "q": "task cancellation timeout"}'

# several URLs, crawl4ai result objects (markdown, links, media, metadata...)
curl -s -X POST $B/crawl -H 'content-type: application/json' \
  -d '{"urls": ["https://example.com", "https://quotes.toscrape.com/"]}'

# the same, streamed as NDJSON (one result per line, then {"status":"completed"})
curl -sN -X POST $B/crawl/stream -H 'content-type: application/json' \
  -d '{"urls": ["https://example.com", "https://httpbin.org/html"]}'

# crawl4ai CSS schema extraction
curl -s -X POST $B/extract -H 'content-type: application/json' -d '{
  "url": "https://quotes.toscrape.com/",
  "schema": {"baseSelector": "div.quote", "fields": [
    {"name": "text",   "selector": "span.text",    "type": "text"},
    {"name": "author", "selector": "small.author", "type": "text"}]}}'

# URL discovery from sitemaps (and/or Common Crawl with "source": "sitemap+cc")
curl -s -X POST $B/seed -H 'content-type: application/json' \
  -d '{"domain": "www.php.net", "source": "sitemap", "pattern": "*ChangeLog*", "limit": 5}'

# background job: returns 202 {task_id}, then poll it
curl -s -X POST $B/crawl/job -H 'content-type: application/json' -d '{"urls": ["https://example.com"]}'
curl -s $B/crawl/job/crawl_xxxxxxxxxxxx

# deep crawl with crawl4ai's crawler_config
curl -s -X POST $B/crawl -H 'content-type: application/json' -d '{
  "urls": ["https://docs.python.org/3/tutorial/index.html"],
  "crawler_config": {"type": "CrawlerRunConfig", "params": {
    "deep_crawl_strategy": {"type": "BFSDeepCrawlStrategy", "params": {"max_depth": 1, "max_pages": 5}}}}}'

# metrics (Prometheus text, or JSON) and the option reference
curl -s "$B/metrics?format=json"
curl -s $B/schema

# MCP over streamable HTTP (see ../mcp/README.md)
curl -s -X POST $B/mcp -H 'content-type: application/json' -H 'accept: application/json, text/event-stream' \
  -d '{"jsonrpc": "2.0", "id": 1, "method": "tools/list"}'
```

LLM endpoints (`/llm/{url}?q=`, `/llm/job`, `/md` with `f=llm`) use `LLM_PROVIDER` and
the provider's API key from the server's environment. `/screenshot`, `/pdf` and
`/execute_js` need the browser plugin (`pushinbr/pam-crawl-browser`) and answer `501`
with an install hint without it.

## Safety defaults

Private, loopback and metadata addresses are refused (`CRAWL_ALLOW_PRIVATE=1` to allow
them), request bodies are capped at 1 MiB, and each request is limited to 100 URLs,
100 pages, depth 5 and 120 s. Every limit has a `CRAWL_*` environment variable
(see `src/Server/Bootstrap.php`).
