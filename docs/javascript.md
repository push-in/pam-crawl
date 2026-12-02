# JavaScript pages

[← Back to README](../README.md)

Most "JavaScript sites" do not need a browser. PAM Crawl climbs a ladder and stops at
the first rung that gets the content:

1. **Hydration data, no JS** — `$page->embedded` reads the state the server already
   shipped in the HTML (Next.js pages and app router flight data, Nuxt 2/3, Remix,
   Apollo/Redux and other state globals).
2. **The JSON APIs behind the page** — `$page->api()` (`src/Discover/ApiDiscovery.php`)
   finds and verifies the endpoints the app calls: Next.js `/_next/data`, Nuxt
   `_payload.json`, Gatsby `page-data`, WordPress REST, Shopify `.json`, and endpoints
   mined from the JS bundles. GET only; names that look like side effects
   (logout, delete, checkout...) are skipped.
3. **`->render()`** (`RenderMode::Auto`, the default mode): plain HTTP first; the browser
   plugin renders only app shells (`$page->isShell`), bot walls and hosts learned to
   need JS. Lightpanda by default, Chrome when screenshots, PDF or MHTML are requested.
4. **`->browser()`** renders every page, like crawl4ai.

Measured: `quotes.toscrape.com/js/` is detected as a shell and rendered in 1.9 s with
Lightpanda (3.2 s with Chrome); Lightpanda uses about 42 MB PSS for 8 tabs against
about 469 MB for Chrome. On the CLI: `--render [auto|always]`, `--engine`, `--profile`,
`--cdp` (see [CLI](#cli)).
