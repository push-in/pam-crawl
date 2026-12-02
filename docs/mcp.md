# MCP server

[← Back to README](../README.md)

```bash
pam crawl mcp            # stdio, for Claude Desktop / Claude Code / any MCP client
```

```json
{ "mcpServers": { "crawl": { "command": "pam", "args": ["crawl", "mcp"] } } }
```

Tools: `md`, `html`, `crawl`, `links`, `seed`, `extract` (CSS/XPath schema), `ask`
(when an LLM is configured), and `screenshot` (PNG image content), `pdf` (embedded PDF
resource) and `execute_js` (script results + Markdown), which need the browser plugin and
otherwise return an error result with the install hint.

Transports on the HTTP server:

| Transport | Endpoint | Notes |
| --- | --- | --- |
| Streamable HTTP | `POST /mcp` | JSON responses, `Mcp-Session-Id` on `initialize` |
| HTTP+SSE (legacy, crawl4ai's) | `GET /mcp/sse`, `POST /mcp/messages/?session_id=` | the stream first sends an `endpoint` event, then every response as a `message` event; POSTs answer `202` |
| WebSocket | `GET /mcp/ws` | not available (`501`), see below |

```json
{ "mcpServers": { "crawl": { "url": "http://127.0.0.1:11235/mcp/sse" } } }
```

SSE sessions are file-backed queues in `CRAWL_STATE_DIR/mcp`, so the POST can land on
any PAM worker: bounded by `CRAWL_MCP_MAX_SESSIONS` (64), `CRAWL_MCP_MAX_QUEUED` (256
messages per session) and `CRAWL_MCP_SSE_TTL` (900 s per stream; the PAM request
timeout is raised to cover it), and a session whose stream stops polling for 30 s is
pruned. The stream waits with `Pam\Async\delay`, so one worker serves the stream and the
POSTs concurrently; on plain PHP use PHP-FPM or `PHP_CLI_SERVER_WORKERS>=2` with
`php -S`. `CRAWL_MCP=0` disables MCP.

Why no `/mcp/ws`: the PAM runtime does support RFC 6455 WebSockets (`Pam\WS\Server`),
but it upgrades only on its own `/ws` route and frames every message in its event
envelope (`{"event", "data", "id"}`), while MCP's WebSocket transport sends raw JSON-RPC
frames on a path of its choosing. Serving it would need the runtime to hand raw frames
to PHP; until then the streamable HTTP and SSE transports cover every MCP client.
