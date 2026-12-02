# MCP server

PAM Crawl exposes its tools over the Model Context Protocol, so any MCP client
(desktop assistants, IDE agents, CLI agents) can fetch pages as Markdown, follow
links, extract data and seed URLs.

Tools: `md`, `html`, `crawl`, `links`, `seed`, `extract` (CSS/XPath schema), `ask`
(when an LLM is configured), and `screenshot`, `pdf`, `execute_js` (these need the
browser plugin `pushinbr/pam-crawl-browser` and otherwise return an error result
with the install hint).

## stdio (local)

The client starts the server as a child process and talks JSON-RPC over stdin/stdout.

```bash
pam vendor/bin/crawl mcp          # in a project that requires pushinbr/pam-crawl
pam bin/crawl mcp                 # from this repository
pam crawl mcp                     # inside a PAM project (pam.json), or with the global CLI
```

[`mcp-stdio.json`](mcp-stdio.json) is a ready client configuration. Use absolute paths
when the client does not start in your project directory, e.g.
`"args": ["/path/to/project/vendor/bin/crawl", "mcp"]`. The `env` block is optional and
enables the `ask` tool with a local Ollama model.

Try it without a client: [`session.jsonl`](session.jsonl) holds an `initialize`
handshake, `tools/list` and two tool calls.

```bash
pam vendor/bin/crawl mcp < examples/mcp/session.jsonl      # or: pam bin/crawl mcp < ...
```

Expected: four JSON-RPC responses, one per line (server info, the tool list, the
Markdown of example.com, the links of quotes.toscrape.com).

## HTTP (remote or shared)

Start the HTTP server (see [`../server/README.md`](../server/README.md)) and point the
client at it; [`mcp-http.json`](mcp-http.json) shows both transports:

| Transport | Endpoint |
| --- | --- |
| Streamable HTTP | `POST http://127.0.0.1:11235/mcp` |
| HTTP+SSE (legacy, crawl4ai's) | `GET /mcp/sse`, then `POST /mcp/messages/?session_id=...` |

```bash
curl -s -X POST http://127.0.0.1:11235/mcp \
  -H 'content-type: application/json' -H 'accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"md","arguments":{"url":"https://example.com"}}}'
```

With `--token` / `CRAWL_API_TOKEN` on the server, add an
`"headers": {"Authorization": "Bearer <token>"}` entry to the client configuration.
`CRAWL_MCP=0` disables MCP on the HTTP server.
