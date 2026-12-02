# Command line

[← Back to README](../README.md)

Inside a PAM project (a `pam.json` manifest, e.g. created by `pam init`) the package
registers `pam crawl`; anywhere else use `pam vendor/bin/crawl` or `php vendor/bin/crawl`
with the same arguments. Data goes to
stdout, progress (`-v`) and errors to stderr. Exit codes: `0` ok, `1` crawl
failed, `2` usage error.

```bash
pam crawl https://example.com -o md                         # Markdown
pam crawl https://example.com -o md-fit -f bm25 --query "pricing"
pam crawl https://docs.example.com --deep-crawl bfs --max-pages 50 --only '/docs/*' -o jsonl -O docs.jsonl -v
cat urls.txt | pam crawl -o jsonl --concurrency 64 > pages.jsonl
pam crawl https://news.ycombinator.com --extract-class 'App\Story' -o json   # uses ./vendor/autoload.php
pam crawl https://shop.example.com -s schema.json -o json   # crawl4ai CSS/XPath schema
pam crawl https://example.com -q "What is this page about?" # needs LLM_PROVIDER / API key
pam crawl seed example.com --pattern '*/blog/*' -n 500
pam crawl map example.com --source sitemap+cc
pam crawl adaptive https://docs.example.com -q "rate limits" --max-pages 20
pam crawl adaptive https://docs.example.com -q "rate limits" --strategy embedding --llm ollama/qwen2.5:3b
pam crawl https://example.com/login --c4a login.c4a -o md   # C4A-Script (browser plugin)
pam crawl https://app.example.com --render                  # render only pages that need JS (plugin)
pam crawl https://app.example.com --render always --engine chrome --no-headless
pam crawl options                                           # every -c key
pam crawl examples                                          # more examples
```

`-c key=value,...` accepts our option names and crawl4ai `CrawlerRunConfig` /
`BrowserConfig` names (`css_selector`, `page_timeout`, `cache_mode`...). Of the
browser settings, `browser_mode=builtin`, `cdp_url`, `user_data_dir`, `headless` and
`browser_type` are honoured (they turn rendering on); the rest are accepted and
ignored. `-C`/`-B`/`-e`/`-f` take crwl-style YAML or JSON files.

## Settings (`crawl config`)

Like crwl's global settings, stored in `$XDG_CONFIG_HOME/pam-crawl/config.json`
(`~/.config/pam-crawl/config.json`, mode 0600; `CRAWL_CONFIG_FILE` overrides the path)
and applied as defaults to every `crawl` run (flags and environment variables win):

```bash
pam crawl config list
pam crawl config set CACHE_MODE use                         # bypass | use | refresh
pam crawl config set DEFAULT_LLM_PROVIDER ollama/qwen2.5:7b
pam crawl config set DEFAULT_LLM_PROVIDER_TOKEN env:OPENAI_API_KEY   # a reference, read at run time
pam crawl config get verbose
pam crawl config unset USER_AGENT_MODE
```

Keys: `DEFAULT_LLM_PROVIDER`, `DEFAULT_LLM_PROVIDER_TOKEN` (secret: never printed in
full; prefer `env:NAME`), `VERBOSE`, `BROWSER_HEADLESS`, `BROWSER_TYPE`
(`auto|chromium|lightpanda`), `CACHE_MODE`, `USER_AGENT_MODE` (`default|random|mobile`),
`JSON_ENSURE_ASCII`.

## Browsers, profiles and CDP (browser plugin)

These commands are implemented by `pushinbr/pam-crawl-browser`; without it they print
the install hint and exit `2`.

```bash
pam crawl browser start [--port 9222] [--no-headless]      # persistent builtin Chrome (CDP)
pam crawl browser status|stop|restart
pam crawl browser view [--url URL] [--open]                 # CDP/DevTools URLs; --open shows a window
pam crawl https://example.com --cdp builtin                 # or -b browser_mode=builtin
pam crawl https://example.com --cdp ws://host:9222/devtools/browser/...   # any CDP endpoint (wss:// too)
pam crawl cdp [--port 9222] [-d DIR] [--headless] [--incognito]   # standalone CDP browser until q
pam crawl profiles create github                            # visible Chrome: log in, press Enter
pam crawl profiles list | delete NAME [--force]
pam crawl https://github.com/settings --profile github -o md
pam crawl shrink github --level aggressive --dry-run        # light | medium | aggressive | minimal
```

The builtin browser keeps its profile in `~/.local/share/pam-crawl/builtin-browser` and
its PID, port and websocket URL in `state.json` there; `stop` signals only that saved
PID, after checking it is still Chrome on that profile. Profiles live in
`~/.local/share/pam-crawl/profiles/<name>` (`$XDG_DATA_HOME` respected) with a portable
`storage_state.json` of their cookies. `shrink` keeps exactly what crawl4ai keeps per
level (cookies, local storage, IndexedDB...) and deletes caches and history.

## Global CLI (like crawl4ai's `crwl`)

```bash
pam composer global require pushinbr/pam-crawl     # or: composer global require pushinbr/pam-crawl
export PATH="$(pam composer global config bin-dir --absolute):$PATH"
crawl https://example.com -o markdown
```

`crawl` runs on PAM (`#!/usr/bin/env pam`). Without PAM, use
`php "$(composer global config bin-dir --absolute)/crawl" ...`.
