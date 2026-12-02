# Benchmarks

[← Back to README](../README.md)

![pam-crawl vs crawl4ai](assets/benchmark.svg)

460 real pages (books.toscrape.com, docs.python.org, quotes.toscrape.com) mirrored
to a local nginx, so the network is not the bottleneck. Every page goes through
Markdown, fit Markdown, links, images and metadata. crawl4ai 0.9.6 with
`PruningContentFilter`; whole process tree measured (Chromium included).
Linux, Core Ultra 9 185H, PAM 2.2.27 (PHP 8.5).

| Tool | Pages/s | Wall time | Peak RAM | CPU time |
| --- | ---: | ---: | ---: | ---: |
| **pam-crawl**, 8 workers (`->workers(8)->map()`) | **448** | 1.0 s | 418 MB | 4.1 s |
| **pam-crawl**, 1 process, concurrency 16 | **141–152** | 3.0 s | **94 MB** | **3.1 s** |
| pam-crawl on plain PHP (no PAM) | 144 | 3.2 s | 93 MB | 3.2 s |
| crawl4ai, `AsyncHTTPCrawlerStrategy`, concurrency 16 | 7.9 | 58 s | 525 MB | 60.8 s |
| crawl4ai, default browser strategy, concurrency 16 | 6.3 | 71 s | 3,774 MB | 153 s |

On one core that is ~18× the throughput of crawl4ai's HTTP mode and ~22× its
browser mode, with ~20× less CPU per page. Reproduce with `bench/pam_bench.php`,
`bench/c4a_bench.py` and `bench/monitor.py`; raw results are in
[`bench/results-2026-12-02.jsonl`](../bench/results-2026-12-02.jsonl).

## Reproduce

See [`bench/README.md`](../bench/README.md).
