<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

use Pam\Crawl\Api\Config;
use Pam\Crawl\Api\Integrations;
use Pam\Crawl\Api\Limits;
use Pam\Crawl\Api\Result;
use Pam\Crawl\Api\Service;
use Pam\Crawl\Api\Unavailable;
use Pam\Crawl\Api\UrlGuard;
use Pam\Crawl\Api\Value;
use Pam\Crawl\Crawl;
use Pam\Crawl\Mcp\Server as McpServer;
use Pam\Crawl\Server\Bootstrap;

/** `crawl` command-line entry point (bin/crawl, `pam crawl`). */
final class Application
{
    public const string ATTRIBUTION = 'This product includes software developed by UncleCode (https://x.com/unclecode) as part of the Crawl4AI project (https://github.com/unclecode/crawl4ai).';

    public const array COMMANDS = ['crawl', 'seed', 'map', 'adaptive', 'serve', 'mcp', 'options', 'examples', 'config', 'browser', 'cdp', 'profiles', 'shrink', 'help', 'version', '__job'];

    /** Commands implemented by the browser plugin (Pam\Crawl\Browser\Manage\Cli). */
    public const array BROWSER_COMMANDS = ['browser', 'cdp', 'profiles', 'shrink'];

    public const string BROWSER_HINT = 'install the browser plugin: pam composer require pushinbr/pam-crawl-browser (needs Google Chrome/Chromium)';

    /** Plugin entry point for BROWSER_COMMANDS: static run(string $command, list<string> $args): int */
    public const string BROWSER_CLI = 'Pam\\Crawl\\Browser\\Manage\\Cli';

    /** @param list<string> $argv including the program name */
    public static function main(array $argv): int
    {
        try {
            return (new self())->run(array_slice($argv, 1));
        } catch (UsageError $e) {
            fwrite(STDERR, "crawl: {$e->getMessage()}\nTry 'crawl --help'.\n");
            return 2;
        } catch (Unavailable | \Pam\Crawl\Llm\LlmException $e) {
            fwrite(STDERR, "crawl: {$e->getMessage()}\n");
            return 1;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'crawl: ' . $e->getMessage() . (getenv('CRAWL_DEBUG') ? "\n" . $e : '') . "\n");
            return 1;
        }
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $command = $args[0] ?? 'help';
        if (in_array($command, self::COMMANDS, true)) {
            array_shift($args);
        } else {
            $command = 'crawl';
        }
        if ($command === 'crawl' && (in_array('-h', $args, true) || in_array('--help', $args, true))) {
            $command = 'help';
        }
        if ($command === 'crawl' && (in_array('-V', $args, true) || in_array('--version', $args, true))) {
            $command = 'version';
        }
        return match ($command) {
            'crawl' => CrawlCommand::fromArgs($args, STDIN)->run(),
            'seed' => $this->seed($args),
            'map' => $this->map($args),
            'adaptive' => $this->adaptive($args),
            'serve' => $this->serve($args),
            'mcp' => $this->mcp($args),
            'options' => $this->options(),
            'examples' => $this->print(self::examples()),
            'config' => $this->config($args),
            'browser', 'cdp', 'profiles', 'shrink' => $this->browserCommand($command, $args),
            'version' => $this->print('pam-crawl ' . Service::VERSION . "\n" . self::ATTRIBUTION),
            '__job' => $this->job($args),
            default => $this->print(self::help()),
        };
    }

    public static function help(): string
    {
        $f = Integrations::features();
        $v = Service::VERSION;
        $attribution = self::ATTRIBUTION;
        $f['adaptive'] = class_exists(\Pam\Crawl\Adaptive\AdaptiveCrawler::class);
        $mark = static fn (bool $on): string => $on ? '' : ' (not installed)';
        return <<<TXT
        pam-crawl {$v}: fast browserless crawler, clean Markdown for LLMs

        Usage:
          crawl <url>... [options]          crawl pages (crwl-compatible)
          crawl seed <domain> [--limit N] [--pattern GLOB] [-o txt|json|jsonl]
          crawl map <domain> [--source sitemap+cc+probe] [-n N]  whole-domain URL map{$mark($f['mapper'])}
          crawl adaptive <url> -q <query> [--max-pages N]  crawl until the query is answered{$mark($f['adaptive'])}
                           [--strategy embedding --embedding-model ollama/nomic-embed-text --llm ollama/qwen2.5:3b]
          crawl serve [--host H] [--port P] [--workers N] [--token T]
          crawl mcp [--allow-private]       MCP server on stdio
          crawl options                     list crawler options (-c keys)
          crawl examples                    usage examples
          crawl config list|get KEY|set KEY VALUE|unset KEY   persistent defaults
          crawl browser status|start|stop|view|restart  builtin CDP browser{$mark($f['browser'])}
          crawl cdp [--port 9222] [-d DIR] [--headless]  standalone CDP browser{$mark($f['browser'])}
          crawl profiles create|list|delete NAME  browser profiles for logged-in crawls{$mark($f['browser'])}
          crawl shrink PROFILE [--level light|medium|aggressive|minimal] [--dry-run]

        Input:     URLs as arguments, -i urls.txt (repeatable), or piped on stdin ("-")
        Output:    -o all|json|jsonl|markdown|md|markdown-fit|md-fit   -O file
                   --include-html  --citations  --json-ensure-ascii  -v (progress on stderr)
        Deep:      --deep-crawl bfs|dfs|best-first  --max-pages N (10)  --depth N (3)
                   --only GLOB  --except GLOB  -k keyword  --sitemap  --robots
        Content:   -f pruning|bm25|main|file.yml  --query Q  --threshold T
                   --selector CSS  --target CSS  --exclude CSS
        Extract:   --extract-class Fqcn [--autoload file.php] [--each CSS]
                   -s schema.json | -e extract.yml{$mark($f['schema'])}
                   -j [instruction]  -q question{$mark($f['llm'])}
        Transport: -c k=v,...  -b k=v,...  -C crawler.yml  -B browser.yml  -H 'Name: value'
                   -A user-agent  --random-ua  --proxy URL  --timeout S  --concurrency N
                   --jitter S  --retry-blocked  --dedupe  --session [cookies.json]  --downloads DIR
        Browser:   --render [auto|always]  --engine auto|chrome|lightpanda  -p/--profile NAME
                   --cdp URL|builtin  --[no-]headless  (-b browser_mode=builtin,cdp_url=...,user_data_dir=...)
                   --c4a script.c4a  (C4A-Script: GO, WAIT, CLICK, TYPE, SCROLL, IF, REPEAT, PROC...)
        Cache:     --cache [path] (default .cache/pam-crawl.sqlite)  --bypass-cache (-bc)

        Exit codes: 0 ok, 1 crawl failed, 2 usage error.

        {$attribution}
        TXT;
    }

    public static function examples(): string
    {
        return <<<'TXT'
        Basic crawl (Markdown of one page):
          crawl https://example.com -o markdown
        Main content only (fit Markdown), focused on a query:
          crawl https://docs.example.com -o md-fit --query "rate limits"
        Several URLs from a file or stdin, JSON lines:
          crawl -i urls.txt -o jsonl -O results.jsonl
          cat urls.txt | crawl - -o md
        Deep crawl (best-first by keywords, 50 pages, depth 3):
          crawl https://example.com --deep-crawl best-first -k pricing -k plans --max-pages 50 --depth 3
        Structured data with a CSS schema / LLM:
          crawl https://shop.example.com -s schema.json -o json
          crawl https://news.example.com -j "titles and authors" -o json
        Ask a question about a page:
          crawl https://example.com/faq -q "Is there a free tier?"
        crwl-style config files and key=value overrides:
          crawl https://example.com -B browser.yml -C crawler.yml -c css_selector=main,word_count_threshold=10
        JavaScript pages (needs pushinbr/pam-crawl-browser):
          crawl https://app.example.com --render                 # render only when the page needs JS
          crawl https://app.example.com --render always --engine chrome
          crawl https://example.com --c4a login.c4a              # C4A-Script actions
        Logged-in crawls with a browser profile:
          crawl profiles create github      # log in in the window, then press Enter
          crawl https://github.com/settings -p github -o md
          crawl shrink github --level aggressive --dry-run
        Builtin browser shared by many crawls:
          crawl browser start && crawl https://example.com --cdp builtin && crawl browser stop
          crawl https://example.com -b browser_mode=builtin
        Persistent defaults:
          crawl config set CACHE_MODE use
          crawl config set DEFAULT_LLM_PROVIDER ollama/qwen2.5:7b
          crawl config set DEFAULT_LLM_PROVIDER_TOKEN env:OPENAI_API_KEY
        Domain URL discovery and site maps:
          crawl seed example.com --pattern "*/blog/*" -o jsonl
          crawl map example.com -o json
        Servers:
          crawl serve --port 11235           # crawl4ai-compatible HTTP API + MCP (/mcp, /mcp/sse)
          crawl mcp                          # MCP on stdio (Claude Desktop, Cursor...)
        TXT;
    }

    /** @param list<string> $args */
    private function config(array $args): int
    {
        $action = $args[0] ?? 'list';
        $settings = UserSettings::load();
        switch ($action) {
            case 'list':
                fwrite(STDOUT, "# {$settings->file}\n");
                foreach (UserSettings::SETTINGS as $key => $def) {
                    $default = is_bool($def['default']) ? ($def['default'] ? 'true' : 'false') : ($def['default'] === '' ? '""' : $def['default']);
                    fwrite(STDOUT, sprintf("%-27s %-22s (default %s)%s\n    %s\n", $key, $settings->display($key), $default, $settings->isSet($key) ? '' : ' [default]', $def['description']));
                }
                return 0;
            case 'get':
                $key = UserSettings::key($args[1] ?? throw new UsageError('config get needs a KEY'));
                fwrite(STDOUT, "{$key} = {$settings->display($key)}\n");
                return 0;
            case 'set':
                $key = UserSettings::key($args[1] ?? throw new UsageError('config set needs KEY VALUE'));
                $settings->set($key, $args[2] ?? throw new UsageError('config set needs KEY VALUE'));
                // a secret shown unmasked is an env reference; a masked one is a raw token on disk
                $note = (UserSettings::SETTINGS[$key]['secret'] ?? false) && $settings->display($key) !== $settings->string($key)
                    ? ' (stored in plain text in a 0600 file; prefer env:VARIABLE)' : '';
                fwrite(STDOUT, "{$key} = {$settings->display($key)}{$note}\n");
                return 0;
            case 'unset':
            case 'reset':
                $key = UserSettings::key($args[1] ?? throw new UsageError('config unset needs a KEY'));
                $settings->unset($key);
                fwrite(STDOUT, "{$key} = {$settings->display($key)} (default)\n");
                return 0;
            default:
                throw new UsageError('config needs list, get KEY, set KEY VALUE or unset KEY');
        }
    }

    /** @param list<string> $args */
    private function browserCommand(string $command, array $args): int
    {
        $cli = self::BROWSER_CLI;
        $run = [$cli, 'run'];
        if (!class_exists('Pam\\Crawl\\Browser\\BrowserRenderer') || !class_exists($cli) || !is_callable($run)) {
            fwrite(STDERR, "crawl {$command}: " . self::BROWSER_HINT . "\n");
            return 2;
        }
        $code = \call_user_func($run, $command, $args);
        return is_int($code) ? $code : 1;
    }

    private function print(string $text): int
    {
        fwrite(STDOUT, rtrim($text) . "\n");
        return 0;
    }

    private function options(): int
    {
        foreach (Config::schema() as $name => $o) {
            fwrite(STDOUT, sprintf("  %-26s %-14s %s\n", $name, $o['type'], $o['description']));
        }
        return 0;
    }

    /** @param list<string> $args */
    private function seed(array $args): int
    {
        $a = Args::parse($args, ['limit' => [Args::VALUE, ['-n'], '1000'], 'pattern' => [Args::VALUE, ['-p']], 'source' => [Args::VALUE, []],
            'query' => [Args::VALUE, []], 'output' => [Args::VALUE, ['-o'], 'txt'], 'output-file' => [Args::VALUE, ['-O']], 'verbose' => [Args::FLAG, ['-v']]]);
        $domain = $a->positional[0] ?? throw new UsageError('seed needs a domain');
        $format = $a->choice('output', ['txt', 'json', 'jsonl'], 'txt');
        $service = new Service(new UrlGuard(allowPrivate: true), Limits::unbounded());
        $options = array_filter(['limit' => $a->int('limit'), 'pattern' => $a->string('pattern'), 'source' => $a->string('source'), 'query' => $a->string('query')], static fn ($v): bool => $v !== null);
        $out = $a->string('output-file') !== null ? Output::toFile((string) $a->string('output-file'), $a->has('verbose')) : new Output(verbose: $a->has('verbose'));
        $rows = $service->seed($domain, $options);
        match ($format) {
            'json' => $out->write(Result::json($rows, pretty: true) . "\n"),
            'jsonl' => array_map(static fn (array $r) => $out->write(Result::json($r) . "\n"), $rows),
            default => array_map(static fn (array $r) => $out->line(Value::text($r['url'] ?? null)), $rows),
        };
        $out->info(count($rows) . ' URLs');
        $out->close();
        return $rows === [] ? 1 : 0;
    }

    /** @param list<string> $args */
    private function map(array $args): int
    {
        $a = Args::parse($args, ['max-pages' => [Args::VALUE, [], '500'], 'depth' => [Args::VALUE, [], '5'], 'source' => [Args::VALUE, ['-s']],
            'limit' => [Args::VALUE, ['-n']], 'query' => [Args::VALUE, []], 'subdomains' => [Args::FLAG, []], 'output' => [Args::VALUE, ['-o'], 'txt'],
            'output-file' => [Args::VALUE, ['-O']], 'verbose' => [Args::FLAG, ['-v']]]);
        $domain = $a->positional[0] ?? throw new UsageError('map needs a domain');
        $site = str_contains($domain, '://') ? $domain : 'https://' . $domain;
        $out = $a->string('output-file') !== null ? Output::toFile((string) $a->string('output-file'), $a->has('verbose')) : new Output(verbose: $a->has('verbose'));
        if (Integrations::mapper()) {
            $map = Integrations::map($site, array_filter(['sources' => $a->string('source'), 'limit' => $a->int('limit'), 'query' => $a->string('query'), 'subdomains' => $a->has('subdomains')]), Crawl::url($site)->options());
            if ($a->string('output') !== 'json') {
                foreach ($map as $row) {
                    $out->line(Value::text($row['url'] ?? null));
                }
                $out->close();
                return $map === [] ? 1 : 0;
            }
            $out->write(Result::json($map, pretty: true) . "\n");
            $out->close();
            return 0;
        }
        // Fallback: sitemap-seeded BFS that records every reachable URL.
        $seen = [];
        $json = $a->string('output') === 'json';
        Crawl::site($site)->sitemap()->limit((int) $a->int('max-pages'))->depth((int) $a->int('depth'))->withoutImages()
            ->each(static function (\Pam\Crawl\Page $page) use (&$seen, $out, $json): void {
                $out->page($page);
                if ($page->ok && !isset($seen[$page->finalUrl])) {
                    $seen[$page->finalUrl] = ['url' => $page->finalUrl, 'depth' => $page->depth, 'title' => $page->meta->title];
                    if (!$json) {
                        $out->line($page->finalUrl);
                    }
                }
            });
        if ($json) {
            $out->write(Result::json(array_values($seen), pretty: true) . "\n");
        }
        $out->close();
        return $seen === [] ? 1 : 0;
    }

    /** @param list<string> $args */
    private function adaptive(array $args): int
    {
        $a = Args::parse($args, ['question' => [Args::VALUE, ['-q']], 'max-pages' => [Args::VALUE, [], '20'], 'depth' => [Args::VALUE, [], '5'],
            'confidence' => [Args::VALUE, [], '0.7'], 'top-k' => [Args::VALUE, ['-k'], '3'], 'output' => [Args::VALUE, ['-o'], 'md'],
            'output-file' => [Args::VALUE, ['-O']], 'export' => [Args::VALUE, []], 'verbose' => [Args::FLAG, ['-v']],
            'strategy' => [Args::VALUE, [], 'statistical'], 'embedding-model' => [Args::VALUE, []], 'llm' => [Args::VALUE, []]]);
        $url = $a->positional[0] ?? throw new UsageError('adaptive needs a start URL');
        $query = $a->string('question') ?? throw new UsageError('adaptive needs -q <query>');
        if (!class_exists(\Pam\Crawl\Adaptive\AdaptiveCrawler::class)) {
            throw new Unavailable('Adaptive crawling (Pam\\Crawl\\Adaptive) is not installed in this build.');
        }
        $format = $a->choice('output', ['md', 'markdown', 'json'], 'md');
        $url = str_contains($url, '://') ? $url : 'https://' . $url;
        $strategy = $a->choice('strategy', ['statistical', 'embedding'], 'statistical') ?? 'statistical';
        $embedding = $a->string('embedding-model') ?? getenv('CRAWL_EMBEDDING_PROVIDER') ?: 'ollama/nomic-embed-text';
        $llm = $a->string('llm');
        $adaptive = new \Pam\Crawl\Adaptive\AdaptiveCrawler(new \Pam\Crawl\Adaptive\Config(
            confidenceThreshold: (float) $a->float('confidence'),
            maxDepth: (int) $a->int('depth'),
            maxPages: (int) $a->int('max-pages'),
            strategy: $strategy,
            embeddingModel: $embedding,
            queryLlmConfig: $strategy !== 'embedding' ? null : ($llm !== null ? new \Pam\Crawl\Llm\Config($llm) : \Pam\Crawl\Api\Integrations::llmConfig()),
        ));
        $state = $adaptive->digest($url, $query);
        $out = $a->string('output-file') !== null ? Output::toFile((string) $a->string('output-file'), $a->has('verbose')) : new Output(verbose: $a->has('verbose'));
        $stats = $adaptive->coverageStats();
        $out->info(sprintf('%d pages, confidence %.2f%s', $stats['pages_crawled'] ?? 0, $adaptive->confidence(), $adaptive->isSufficient() ? ' (sufficient)' : ''));
        $top = $adaptive->relevantContent((int) $a->int('top-k'));
        if ($a->string('export') !== null) {
            $adaptive->exportKnowledgeBase((string) $a->string('export'));
        }
        if ($format === 'json') {
            $out->write(Result::json(['query' => $query, 'sufficient' => $adaptive->isSufficient(), 'stats' => $stats,
                'crawl_order' => $state->crawlOrder, 'relevant' => $top], pretty: true) . "\n");
        } else {
            foreach ($top as $hit) {
                $out->write(sprintf("<!-- %s (score %.3f) -->\n%s\n\n", $hit['url'], $hit['score'], rtrim((string) $hit['content'])));
            }
        }
        $out->close();
        return $top === [] ? 1 : 0;
    }

    /** @param list<string> $args */
    private function serve(array $args): int
    {
        $a = Args::parse($args, ['host' => [Args::VALUE, []], 'port' => [Args::VALUE, ['-p']], 'workers' => [Args::VALUE, ['-w'], '1'],
            'token' => [Args::VALUE, []], 'allow-private' => [Args::FLAG, []], 'cache' => [Args::OPTIONAL, []]]);
        $env = array_filter([
            'CRAWL_HOST' => $a->string('host'),
            'CRAWL_PORT' => $a->string('port'),
            'CRAWL_API_TOKEN' => $a->string('token'),
            'CRAWL_ALLOW_PRIVATE' => $a->has('allow-private') ? '1' : null,
            'CRAWL_CACHE' => $a->get('cache') === null ? null : (Value::text($a->get('cache')) ?: '1'),
        ], static fn ($v): bool => $v !== null);
        foreach ($env as $k => $v) {
            putenv("{$k}={$v}");
        }
        $workers = (int) $a->int('workers');
        $host = getenv('CRAWL_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('CRAWL_PORT') ?: 11235);
        Bootstrap::assertTokenForBind($host);
        if (!Bootstrap::onPam()) {
            // plain PHP: the built-in web server with server.php as router (development use)
            fwrite(STDERR, "pam-crawl on plain PHP: http://{$host}:{$port} (php -S, single process; use PAM or PHP-FPM in production)\n");
            passthru(escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg($host . ':' . $port) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/server.php'), $code);
            return (int) $code;
        }
        fwrite(STDERR, "pam-crawl listening on http://{$host}:{$port} ({$workers} worker" . ($workers === 1 ? '' : 's') . ")\n");
        if ($workers > 1) {
            if (!function_exists('pcntl_exec')) {
                throw new \RuntimeException('Multiple workers need pcntl; run `pam start server.php --workers N` instead.');
            }
            pcntl_exec(PHP_BINARY, ['start', dirname(__DIR__, 2) . '/server.php', '--workers', (string) $workers]);
            throw new \RuntimeException('Could not exec `pam start`.');
        }
        Bootstrap::serve($host, $port);
        return 0;
    }

    /** @param list<string> $args */
    private function mcp(array $args): int
    {
        $a = Args::parse($args, ['allow-private' => [Args::FLAG, []]]);
        $guard = UrlGuard::fromEnv();
        if ($a->has('allow-private')) {
            $guard = new UrlGuard(true, $guard->allowHosts, $guard->blockHosts);
        }
        $env = Service::fromEnv();
        (new McpServer(new Service($guard, $env->limits)))->serveStdio();
        return 0;
    }

    /** @param list<string> $args */
    private function job(array $args): int
    {
        $id = $args[0] ?? throw new UsageError('__job needs an id');
        Bootstrap::jobs()->run($id);
        return 0;
    }
}
