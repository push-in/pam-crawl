# Usage: python c4a_bench.py urls.txt [concurrency] [browser|http]
import asyncio, json, os, sys, time, resource
from crawl4ai import AsyncWebCrawler, BrowserConfig, CrawlerRunConfig, CacheMode
from crawl4ai.markdown_generation_strategy import DefaultMarkdownGenerator
from crawl4ai.content_filter_strategy import PruningContentFilter
from crawl4ai.async_dispatcher import MemoryAdaptiveDispatcher

urls = [u.strip() for u in open(sys.argv[1]) if u.strip()]
conc = int(sys.argv[2]) if len(sys.argv) > 2 else 16
mode = sys.argv[3] if len(sys.argv) > 3 else "browser"

GPU_ARGS = ["--use-gl=angle", "--use-angle=gl-egl", "--ignore-gpu-blocklist", "--enable-gpu"]

async def main():
    md = DefaultMarkdownGenerator(content_filter=PruningContentFilter(threshold=0.48))
    run = CrawlerRunConfig(cache_mode=CacheMode.BYPASS, markdown_generator=md, verbose=False, stream=True)
    kwargs = {}
    if mode == "http":
        from crawl4ai.async_crawler_strategy import AsyncHTTPCrawlerStrategy
        kwargs["crawler_strategy"] = AsyncHTTPCrawlerStrategy()
    browser = BrowserConfig(headless=True, verbose=False, extra_args=GPU_ARGS)
    t = time.time(); ok = 0; html = 0; mdb = 0; fit = 0
    async with AsyncWebCrawler(config=browser, **kwargs) as crawler:
        disp = MemoryAdaptiveDispatcher(max_session_permit=conc, memory_threshold_percent=97.0)
        async for r in await crawler.arun_many(urls, config=run, dispatcher=disp):
            if not r.success:
                print("fail", r.url, r.error_message, file=sys.stderr); continue
            ok += 1; html += len(r.html or ""); mdb += len(r.markdown.raw_markdown or ""); fit += len(r.markdown.fit_markdown or "")
    el = time.time() - t
    print(json.dumps({"tool": f"crawl4ai-{mode}", "pages": ok, "seconds": round(el, 3), "pages_per_sec": round(ok / el, 1),
        "html_mb": round(html / 1e6, 1), "md_mb": round(mdb / 1e6, 2), "fit_mb": round(fit / 1e6, 2)}))

asyncio.run(main())
