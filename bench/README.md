# Benchmarks

1. Build a corpus of real pages with pam-crawl itself (polite, robots.txt respected):
   `pam bench/mirror_corpus.php /tmp/corpus` → writes pages and `urls.txt`.
2. Serve it locally so the network is not the bottleneck, e.g.
   `docker run --rm -d --cpus 2 -p 127.0.0.1:18765:80 -v /tmp/corpus:/usr/share/nginx/html:ro nginx:alpine`
   and prefix `urls.txt` lines with `http://127.0.0.1:18765/`.
3. Run each tool under the process-tree monitor (needs `pip install psutil crawl4ai`):
   - `python bench/monitor.py -- pam bench/pam_bench.php urls.txt 16`
   - `python bench/monitor.py -- pam bench/pam_parallel_bench.php urls.txt 8`
   - `python bench/monitor.py -- python bench/c4a_bench.py urls.txt 16 http`
   - `python bench/monitor.py -- python bench/c4a_bench.py urls.txt 16 browser`
