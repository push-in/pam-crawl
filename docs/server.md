# HTTP API and Docker

[← Back to README](../README.md)

## Server

The server runs on the PAM runtime's built-in HTTP server (persistent workers,
no framework dependency) and speaks crawl4ai's request/response shapes.

```bash
pam crawl serve --port 11235                                # one worker
pam crawl serve --workers 4 --token secret                  # PAM cluster (pam start)
CRAWL_HOST=0.0.0.0 pam start vendor/pushinbr/pam-crawl/server.php --workers 4
```

| Endpoint | Body / query | Returns |
| --- | --- | --- |
| `POST /crawl` | `{urls[1..100], crawler_config?, browser_config?, options?, include_html?}` | `{success, results[], server_processing_time_s}` |
| `POST /crawl/stream` | same | NDJSON, one result per line, then `{"status":"completed"}` |
| `POST /md` | `{url, f: fit\|raw\|bm25\|pruning\|llm, q?, c?}` | `{url, filter, query, cache, markdown, success}` |
| `POST /html` | `{url}` | `{html, url, success}` (cleaned, schema-ready) |
| `POST /extract` | `{url, schema}` or `{url, dto, each?}` | `{success, url, data}` |
| `POST /seed` | `{domain, limit?, pattern?, source?, query?}` | `{success, domain, count, urls[]}` |
| `POST /crawl/job` · `GET /crawl/job/{id}` | crawl body + `webhook_config` | `202 {task_id}` · `{status, result\|error}` |
| `POST /llm/job` · `GET /llm/job/{id}` · `GET /llm/{url}?q=` | `{url, q, schema?}` | LLM answer / extraction |
| `POST /mcp` | JSON-RPC 2.0 | MCP (streamable HTTP, JSON responses) |
| `GET /mcp/sse` · `POST /mcp/messages/?session_id=` | JSON-RPC 2.0 | MCP legacy HTTP+SSE transport (crawl4ai's) |
| `POST /screenshot` · `POST /pdf` | `{url, screenshot_wait_for?, wait_for_images?}` · `{url}` | `{success, screenshot}` · `{success, pdf}` (base64) |
| `POST /execute_js` | `{url, scripts[]}` | crawl result + `js_execution_result` |
| `GET /ask` | `?query=&context_type=doc\|code\|all&score_ratio=0.5&max_results=20` | BM25 hits over this package's README and code |
| `GET /playground` · `GET /dashboard` (`/monitor`) | | interactive request builder · live stats |
| `GET /health` · `GET /metrics` · `GET /schema` | `?format=json` on metrics | status · Prometheus text or JSON · option reference |

`/playground` and `/dashboard` are single self-contained pages (no CDN, no build step,
light/dark). The dashboard polls `/metrics?format=json` every 2 s only while its tab is
visible. `/screenshot`, `/pdf` and `/execute_js` need the browser plugin
(`pam composer require pushinbr/pam-crawl-browser`) and answer `501` with that hint
without it.

Safety defaults: optional bearer token (`CRAWL_API_TOKEN`; `/health`, `/playground`
and `/dashboard` stay public and carry no data); private, loopback, link-local and metadata addresses are refused
(`CRAWL_ALLOW_PRIVATE=1` to disable). Before each transfer the guard resolves the host
(A and AAAA), refuses it when any address is not public, and pins the transfer to the
address it checked (`CURLOPT_RESOLVE`), so a name that points inside never gets a TCP
connection and a DNS answer that changes after the check is never used. Redirects are
followed by the crawler, one checked hop at a time; deep-crawl links, robots.txt, the
`/seed` checks (`extract_head`, `live_check`, their redirect hops included), the `<head>`
peeks of `SeoFilter` and `ContentRelevanceFilter` in a guarded crawl, and webhooks go
through the same check. The
connected peer IP is also re-checked on every transfer, as a second layer. With a proxy
(`proxy` in the crawler config), the proxy resolves the destination, so the guard checks
the URL and the proxy's address, not the destination's. The browser endpoints apply
the same guard to every request the page makes (redirects, images, `fetch()`):
pushinbr/pam-crawl-browser 0.1.4 or newer fetches them through it and keeps Chrome
from resolving or connecting anything itself, WebSockets included, and they refuse
to run with an older plugin. The guard needs libcurl 7.80 or newer
(`CURLOPT_PREREQFUNCTION`): without it, requests fail instead of skipping the
address check; 1 MiB request bodies, 100
URLs, 100 pages, depth 5 and a 120 s deadline per request; jobs run in detached
processes with a bounded, TTL-pruned store shared by all workers. Every limit
has a `CRAWL_*` variable (see `src/Server/Bootstrap.php`).

## Docker

The image ships the PAM runtime (official installer), poppler-utils for PDFs and the
package, and runs `pam start server.php` as a non-root user on port 11235 (crawl4ai's
port). It is about 250 MB.

```bash
docker build -t pam-crawl .
docker run -d -p 127.0.0.1:11235:11235 -e CRAWL_API_TOKEN=secret pam-crawl
curl localhost:11235/health                                  # then open /playground

docker compose up -d                                         # resource-limited service with healthcheck
docker compose --profile browser up -d crawl-browser         # Chromium + pushinbr/pam-crawl-browser on :11236
```

Environment: `CRAWL_API_TOKEN` (bearer auth), `CRAWL_WORKERS` (default 2),
`CRAWL_MAX_PAGES/URLS/DEPTH/CONCURRENCY`, `CRAWL_DEADLINE`, `CRAWL_CACHE`,
`CRAWL_ALLOW_PRIVATE`, and LLM keys (`LLM_PROVIDER`, `OPENAI_API_KEY`,
`ANTHROPIC_API_KEY`, `GEMINI_API_KEY`...). State and metrics live in the `/data` volume.
Pin the runtime with `--build-arg PAM_VERSION=v2.2.27`.
