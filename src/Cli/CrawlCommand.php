<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

use Pam\Crawl\Api\Config;
use Pam\Crawl\Api\Integrations;
use Pam\Crawl\Api\Result;
use Pam\Crawl\Api\Value;
use Pam\Crawl\Api\Yaml;
use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Content\Filter;
use Pam\Crawl\Crawl;
use Pam\Crawl\Crawler;
use Pam\Crawl\Page;

/** `crawl <url>...`: crwl-compatible crawl with streaming output. */
final class CrawlCommand
{
    public const array OUTPUTS = ['all', 'json', 'jsonl', 'markdown', 'md', 'markdown-fit', 'md-fit'];

    /** @return array<string, array{0: string, 1?: list<string>, 2?: mixed}> */
    public static function spec(): array
    {
        return [
            'output' => [Args::VALUE, ['-o'], 'all'],
            'output-file' => [Args::VALUE, ['-O']],
            'input' => [Args::LIST, ['-i']],
            'deep-crawl' => [Args::VALUE, []],
            'max-pages' => [Args::VALUE, []],
            'depth' => [Args::VALUE, ['-d']],
            'question' => [Args::VALUE, ['-q']],
            'json-extract' => [Args::OPTIONAL, ['-j']],
            'schema' => [Args::VALUE, ['-s']],
            'extraction-config' => [Args::VALUE, ['-e']],
            'filter' => [Args::VALUE, ['-f']],
            'filter-config' => [Args::VALUE, []],
            'query' => [Args::VALUE, []],
            'threshold' => [Args::VALUE, []],
            'crawler' => [Args::LIST, ['-c']],
            'browser' => [Args::LIST, ['-b']],
            'crawler-config' => [Args::VALUE, ['-C']],
            'browser-config' => [Args::VALUE, ['-B']],
            'bypass-cache' => [Args::FLAG, ['-bc']],
            'cache' => [Args::OPTIONAL, []],
            'robots' => [Args::FLAG, []],
            'concurrency' => [Args::VALUE, []],
            'only' => [Args::LIST, []],
            'except' => [Args::LIST, []],
            'keyword' => [Args::LIST, ['-k']],
            'sitemap' => [Args::FLAG, []],
            'selector' => [Args::VALUE, []],
            'target' => [Args::LIST, []],
            'exclude' => [Args::LIST, []],
            'header' => [Args::LIST, ['-H']],
            'user-agent' => [Args::VALUE, ['-A']],
            'proxy' => [Args::LIST, []],
            'timeout' => [Args::VALUE, []],
            'include-html' => [Args::FLAG, []],
            'random-ua' => [Args::FLAG, []],
            'jitter' => [Args::VALUE, []],
            'dedupe' => [Args::FLAG, []],
            'retry-blocked' => [Args::FLAG, []],
            'session' => [Args::OPTIONAL, []],
            'downloads' => [Args::VALUE, []],
            'c4a' => [Args::VALUE, []],
            'citations' => [Args::FLAG, []],
            'extract-class' => [Args::VALUE, []],
            'autoload' => [Args::LIST, []],
            'each' => [Args::VALUE, []],
            'json-ensure-ascii' => [Args::FLAG, []],
            'render' => [Args::OPTIONAL, []],
            'engine' => [Args::VALUE, []],
            'profile' => [Args::VALUE, ['-p']],
            'cdp' => [Args::VALUE, []],
            'headless' => [Args::FLAG, []],
            'verbose' => [Args::FLAG, ['-v']],
            'help' => [Args::FLAG, ['-h']],
        ];
    }

    /** @var list<string> */
    public array $urls = [];
    public string $output = 'all';
    public ?string $outputFile = null;
    public ?string $question = null;
    /** none | llm | schema | class */
    public string $extractKind = 'none';
    public ?Filter $fit = null;
    public bool $verbose = false;
    public bool $ascii = false;
    public bool $html = false;
    public bool $citations = false;
    public bool $deep = false;
    /** @var list<string> */
    public array $ignored = [];
    public Crawler $crawler;

    /** @var (\Closure(Page): mixed)|null */
    private ?\Closure $extractor = null;

    /**
     * @param list<string> $argv
     * @param resource|null $stdin read URLs from it when no URL argument is given and it is not a TTY
     */
    public static function fromArgs(array $argv, $stdin = null): self
    {
        $a = Args::parse($argv, self::spec());
        $settings = UserSettings::load();
        $settings->applyLlmEnv();
        $self = new self();
        $self->output = (string) $a->choice('output', self::OUTPUTS, 'all');
        $self->outputFile = $a->string('output-file');
        $self->verbose = $a->get('verbose') !== null ? $a->has('verbose') : $settings->bool('VERBOSE');
        $self->ascii = $a->get('json-ensure-ascii') !== null ? $a->has('json-ensure-ascii') : $settings->bool('JSON_ENSURE_ASCII');
        $self->html = $a->has('include-html');
        $self->citations = $a->has('citations');
        $self->question = $a->string('question');
        $self->urls = self::urls($a, $stdin);

        // options: config files < -b/-c key=values < dedicated flags
        $options = Config::merge(
            $a->string('browser-config') !== null ? Yaml::file((string) $a->string('browser-config')) : [],
            $a->string('crawler-config') !== null ? Yaml::file((string) $a->string('crawler-config')) : [],
        );
        foreach ([...$a->list('browser'), ...$a->list('crawler')] as $kv) {
            try {
                $options = array_replace($options, Value::keyValues($kv));
            } catch (\InvalidArgumentException $e) {
                throw new UsageError('-c/-b: ' . $e->getMessage());
            }
        }
        $browser = self::browserSettings($a, $options, $settings);
        $strategy = $a->choice('deep-crawl', ['bfs', 'dfs', 'best-first', 'best_first', 'bestfirst']);
        if ($strategy !== null) {
            $options['strategy'] = $strategy;
            $options['max_pages'] ??= $a->int('max-pages', 10);
        }
        foreach (['max-pages' => 'max_pages', 'depth' => 'depth', 'concurrency' => 'concurrency'] as $flag => $key) {
            if ($a->get($flag) !== null) {
                $options[$key] = $a->int($flag);
            }
        }
        foreach (['only', 'except', 'target', 'proxy'] as $flag) {
            if ($a->list($flag) !== []) {
                $options[$flag] = $a->list($flag);
            }
        }
        if ($a->list('keyword') !== []) {
            $options['keywords'] = $a->list('keyword');
            $options['strategy'] ??= 'best-first';
        }
        if ($a->list('exclude') !== []) {
            $options['exclude'] = implode(', ', $a->list('exclude'));
        }
        if ($a->has('sitemap')) {
            $options['sitemap'] = true;
        }
        if ($a->has('robots')) {
            $options['robots'] = true;
        }
        foreach (['random-ua' => 'random_user_agent', 'dedupe' => 'dedupe_content', 'retry-blocked' => 'retry_blocked'] as $flag => $key) {
            if ($a->has($flag)) {
                $options[$key] = true;
            }
        }
        if ($a->get('jitter') !== null) {
            $options['jitter'] = $a->float('jitter');
        }
        foreach (['selector' => 'selector', 'user-agent' => 'user_agent', 'timeout' => 'timeout'] as $flag => $key) {
            if ($a->string($flag) !== null) {
                $options[$key] = $a->string($flag);
            }
        }
        if (!isset($options['user_agent']) && !isset($options['random_user_agent'])) {
            match ($settings->string('USER_AGENT_MODE')) {
                'random' => $options['random_user_agent'] = true,
                'mobile' => $options['user_agent'] = \Pam\Crawl\Fetch\UserAgent::random('mobile', 'android', 'chrome'),
                default => null,
            };
        }
        if ($a->list('header') !== []) {
            $headers = [];
            foreach ($a->list('header') as $h) {
                [$k, $v] = array_pad(explode(':', $h, 2), 2, '');
                $headers[trim($k)] = trim($v);
            }
            $options['headers'] = $headers + (array) ($options['headers'] ?? []);
        }
        $cacheMode = null;
        if (array_key_exists('cache_mode', $options) || array_key_exists('cache', $options)) {
            $cacheMode = Config::cacheMode($options['cache_mode'] ?? $options['cache']);
            unset($options['cache_mode'], $options['cache']);
        } elseif ($a->get('cache') === null && !$a->has('bypass-cache')) {
            $cacheMode = match ($settings->string('CACHE_MODE')) {
                'use' => CacheMode::Enabled,
                'refresh' => CacheMode::WriteOnly,
                default => null,
            };
        }
        $self->deep = Config::isDeep($options);
        try {
            [$crawler, $ignored] = Config::build($self->urls, $options, defaultPages: 10);
        } catch (\InvalidArgumentException $e) {
            throw new UsageError($e->getMessage());
        }
        $self->ignored = array_values(array_filter($ignored, static fn (string $k): bool => !Config::isBrowserOnly($k)));

        // cache: off unless --cache / -c cache_mode=...; --bypass-cache refreshes it
        $cachePath = $a->get('cache');
        if ($cachePath !== null || ($cacheMode !== null && $cacheMode !== CacheMode::Disabled)) {
            $crawler = $crawler->cache(is_string($cachePath) && $cachePath !== '' ? $cachePath : true, mode: $cacheMode ?? CacheMode::Enabled);
        }
        if ($a->has('bypass-cache')) {
            $crawler = $crawler->cacheMode($crawler->options()->cachePath === null ? CacheMode::Disabled : CacheMode::Bypass);
        }
        if ($a->get('session') !== null) {
            $crawler = $crawler->session($a->string('session') ?: null);
        }
        if ($a->string('downloads') !== null) {
            $crawler = $crawler->downloads((string) $a->string('downloads'));
        }
        if ($a->string('c4a') !== null) {
            $crawler = self::c4a($crawler, (string) $a->string('c4a'));
        }
        if ($browser !== null) {
            [$mode, $changes] = $browser;
            $crawler = $crawler->render(null, $mode)->renderOptions(static fn (\Pam\Crawl\Render\RenderOptions $o) => $o->with($changes));
        }
        $self->crawler = $crawler;

        // content filter for fit markdown
        $filter = $a->string('filter');
        if ($a->string('filter-config') !== null || ($filter !== null && is_file($filter))) {
            $self->fit = Config::filter(Yaml::file((string) ($a->string('filter-config') ?? $filter)));
        } elseif ($filter !== null) {
            try {
                $self->fit = \Pam\Crawl\Api\Service::fitFilter($filter, $a->string('query'), $a->float('threshold'));
            } catch (\InvalidArgumentException $e) {
                throw new UsageError($e->getMessage());
            }
        } elseif ($a->string('query') !== null) {
            $self->fit = new \Pam\Crawl\Content\Bm25Filter($a->string('query'));
        }

        $self->configureExtraction($a);
        if ($self->output === 'json' && $self->extractKind === 'none') {
            throw new UsageError('-o json prints extracted data: add -j, -s, -e or --extract-class (or use -o all)');
        }
        return $self;
    }

    /**
     * Browser flags (--render, --engine, --profile, --cdp, --[no-]headless) and crwl's
     * browser keys (-b browser_mode=builtin, cdp_url, user_data_dir, headless, browser_type),
     * with the user settings as defaults. Null when the crawl stays plain HTTP.
     * @param array<string, mixed> $options browser keys are removed from it
     * @return array{\Pam\Crawl\Render\RenderMode, array<string, mixed>}|null
     */
    public static function browserSettings(Args $a, array &$options, UserSettings $settings): ?array
    {
        $keys = [];
        foreach ($options as $k => $v) {
            $norm = strtolower(str_replace(['_', '-'], '', (string) $k));
            if (in_array($norm, ['browsermode', 'cdpurl', 'userdatadir', 'headless', 'browsertype', 'usemanagedbrowser', 'usepersistentcontext'], true)) {
                $keys[$norm] = $v;
                unset($options[$k]);
            }
        }
        $text = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $render = $a->get('render');
        $cdp = $a->string('cdp') ?? $text($keys['cdpurl'] ?? null);
        if ($cdp === null && strtolower((string) $text($keys['browsermode'] ?? null)) === 'builtin') {
            $cdp = 'builtin';
        }
        $profile = $a->string('profile');
        $userDataDir = $profile !== null ? Paths::profile($profile) : $text($keys['userdatadir'] ?? null);
        if ($render === null && $cdp === null && $userDataDir === null && $a->string('engine') === null) {
            return null;
        }
        if (!\Pam\Crawl\Api\Integrations::browser()) {
            throw new UsageError('rendering needs the browser plugin: ' . Application::BROWSER_HINT);
        }
        $mode = match (strtolower(is_string($render) ? $render : '')) {
            '', 'auto' => $cdp !== null || $userDataDir !== null ? \Pam\Crawl\Render\RenderMode::Always : \Pam\Crawl\Render\RenderMode::Auto,
            'always', 'all', 'browser' => \Pam\Crawl\Render\RenderMode::Always,
            default => throw new UsageError('--render must be auto or always'),
        };
        $engine = $a->string('engine') ?? $text($keys['browsertype'] ?? null) ?? $settings->string('BROWSER_TYPE');
        $engine = match (strtolower($engine)) {
            'chromium', 'chrome' => 'chrome',
            'lightpanda' => 'lightpanda',
            'auto', 'default' => 'auto',
            default => throw new UsageError('--engine must be auto, chrome or lightpanda'),
        };
        if ($cdp !== null) {
            $engine = $cdp === 'builtin' ? Paths::builtinCdpUrl() : $cdp;
            if (preg_match('#^(ws|http)s?://#i', $engine) !== 1) {
                throw new UsageError('--cdp must be a ws://, wss://, http:// or https:// CDP endpoint (or "builtin")');
            }
        } elseif ($userDataDir !== null) {
            $engine = 'chrome'; // a persistent profile is a Chrome profile
        }
        $headless = $a->get('headless') !== null ? $a->has('headless')
            : (array_key_exists('headless', $keys) ? \Pam\Crawl\Api\Value::bool($keys['headless']) : $settings->bool('BROWSER_HEADLESS'));
        return [$mode, ['engine' => $engine, 'headless' => $headless, 'userDataDir' => $userDataDir]];
    }

    /** Compile a C4A-Script file into the crawler's page scripts. */
    private static function c4a(Crawler $crawler, string $file): Crawler
    {
        $source = is_file($file) ? @file_get_contents($file) : false;
        if ($source === false) {
            throw new UsageError("--c4a: cannot read {$file}");
        }
        try {
            return $crawler->script($source, dirname($file));
        } catch (\Pam\Crawl\Script\CompileError $e) {
            throw new UsageError("--c4a {$file}: " . ($e->error()?->formattedMessage() ?? $e->getMessage()));
        }
    }

    /** @return int exit code */
    public function run(?Output $out = null): int
    {
        $out ??= $this->outputFile !== null ? Output::toFile($this->outputFile, $this->verbose) : new Output(verbose: $this->verbose);
        foreach ($this->ignored as $key) {
            $out->warn("option \"{$key}\" is not supported and was ignored");
        }
        $start = microtime(true);
        $pages = $failed = $bytes = 0;
        $seedFailed = false;
        $list = $this->question === null && $this->output === 'all' && (count($this->urls) > 1 || $this->deep);
        $listJson = $this->question === null && $this->output === 'json' && (count($this->urls) > 1 || $this->deep);
        $first = true;
        if ($list || $listJson) {
            $out->write("[\n");
        }
        try {
            foreach ($this->crawler->stream() as $page) {
                ++$pages;
                $bytes += strlen($page->html);
                if (!$page->ok) {
                    ++$failed;
                    $seedFailed = $seedFailed || $page->depth === 0;
                    if (!$this->verbose) {
                        $out->error($page->url . ': ' . ($page->error ?? 'failed'));
                    }
                }
                $out->page($page);
                $this->emit($out, $page, $first, $list, $listJson);
                $first = false;
                $page->free();
            }
        } finally {
            if ($list || $listJson) {
                $out->write("\n]\n");
            }
            $out->summary($pages, $failed, $bytes, microtime(true) - $start);
            $out->close();
        }
        if ($pages === 0) {
            $out->error('nothing was crawled');
            return 1;
        }
        return $failed === $pages || $seedFailed ? 1 : 0;
    }

    private function emit(Output $out, Page $page, bool $first, bool $list, bool $listJson): void
    {
        $extracted = $page->ok && $this->extractor !== null ? $this->safeExtract($out, $page) : null;
        $multi = count($this->urls) > 1 || $this->deep;
        if ($this->question !== null) {
            if (!$page->ok) {
                return;
            }
            $answer = Integrations::ask($page, $this->question);
            $out->line($multi ? "## {$page->url}\n\n{$answer}\n" : $answer);
            return;
        }
        switch ($this->output) {
            case 'markdown':
            case 'md':
            case 'markdown-fit':
            case 'md-fit':
                if (!$page->ok) {
                    return;
                }
                $fit = str_ends_with($this->output, 'fit');
                $md = match (true) {
                    $fit && $this->fit !== null => $page->markdown(citations: $this->citations, filter: $this->fit),
                    $fit => $this->citations ? $page->content->cited() : $page->content->raw,
                    default => $this->citations ? $page->markdown->cited() : $page->markdown->raw,
                };
                $out->write(($multi ? "<!-- {$page->url} -->\n" : '') . rtrim($md) . "\n" . ($multi ? "\n" : ''));
                return;
            case 'json':
                $data = Result::json($listJson ? ['url' => $page->url, 'data' => $extracted] : $extracted, pretty: !$listJson, ascii: $this->ascii);
                $out->write($listJson ? ($first ? '' : ",\n") . '  ' . $data : $data . "\n");
                return;
            case 'jsonl':
                $out->write(Result::json(Result::fromPage($page, $this->html, $this->fit, $extracted), ascii: $this->ascii) . "\n");
                return;
            default:
                $row = Result::fromPage($page, $this->html, $this->fit, $extracted);
                if ($list) {
                    $out->write(($first ? '' : ",\n") . Result::json($row, ascii: $this->ascii));
                } else {
                    $out->write(Result::json($row, pretty: true, ascii: $this->ascii) . "\n");
                }
        }
    }

    private function safeExtract(Output $out, Page $page): mixed
    {
        if ($this->extractor === null) {
            return null;
        }
        try {
            return ($this->extractor)($page);
        } catch (\Pam\Crawl\Api\Unavailable $e) {
            throw $e;
        } catch (\Throwable $e) {
            $out->warn("{$page->url}: extraction failed: {$e->getMessage()}");
            return null;
        }
    }

    private function configureExtraction(Args $a): void
    {
        $schemaFile = $a->string('schema');
        $schema = $schemaFile !== null ? Value::assoc(Yaml::file($schemaFile)) : null;
        $instruction = $a->get('json-extract');
        $configFile = $a->string('extraction-config');
        $class = $a->string('extract-class');

        if ($class !== null) {
            foreach ($a->list('autoload') as $file) {
                if (!is_file($file)) {
                    throw new UsageError("--autoload: {$file} not found");
                }
                require_once $file;
            }
            $class = ltrim($class, '\\');
            if (!class_exists($class)) {
                throw new UsageError("--extract-class: class {$class} not found (use --autoload path/to/autoload.php)");
            }
            $each = $a->string('each');
            $this->extractKind = 'class';
            $this->extractor = static function (Page $page) use ($class, $each): mixed {
                $items = Result::plain($page->extractAll($class, $each));
                $hasItem = (new \ReflectionClass($class))->getAttributes(\Pam\Crawl\Extract\Item::class) !== [];
                return $each === null && !$hasItem ? (is_array($items) ? ($items[0] ?? null) : null) : $items;
            };
            return;
        }
        if ($configFile !== null) {
            $config = Config::unwrap(Yaml::file($configFile));
            $config = is_array($config) ? $config : [];
            $type = strtolower(Value::text($config['type'] ?? $config['__type'] ?? ''));
            $params = is_array($config['params'] ?? null) ? $config['params'] : $config;
            if (str_contains($type, 'llm')) {
                $instruction = Value::text($params['instruction'] ?? $instruction ?? '');
                $schema = is_array($params['schema'] ?? null) ? Value::assoc($params['schema']) : $schema;
            } else {
                $schema = Value::assoc(is_array($params['schema'] ?? null) ? $params['schema'] : $params);
            }
        }
        if ($instruction !== null) {
            if (!Integrations::llm()) {
                throw new UsageError('-j needs LLM support (Pam\\Crawl\\Llm), which is not installed');
            }
            $this->extractKind = 'llm';
            $this->extractor = static fn (Page $page): mixed => Integrations::llmExtract($page, Value::text($instruction) ?: 'Extract the main structured data of this page.', $schema);
            return;
        }
        if ($schema !== null) {
            if (!isset($schema['baseSelector']) && !isset($schema['base_selector'])) {
                throw new UsageError('schema needs a baseSelector (crawl4ai JsonCssExtractionStrategy format)');
            }
            if (!Integrations::schema()) {
                throw new UsageError('schema extraction needs Pam\\Crawl\\Extract\\Schema, which is not installed');
            }
            $this->extractKind = 'schema';
            $this->extractor = static fn (Page $page): mixed => Integrations::schemaExtract($page, $schema);
        }
        if ($this->question !== null && !Integrations::llm()) {
            throw new UsageError('-q needs LLM support (Pam\\Crawl\\Llm), which is not installed');
        }
    }

    /**
     * @param resource|null $stdin
     * @return list<string>
     */
    private static function urls(Args $a, $stdin): array
    {
        $raw = $a->positional;
        foreach ($a->list('input') as $file) {
            $fh = $file === '-' ? $stdin : @fopen($file, 'rb');
            if (!is_resource($fh)) {
                throw new UsageError("-i: cannot read {$file}");
            }
            array_push($raw, ...self::lines($fh));
        }
        $fromStdin = in_array('-', $raw, true);
        $raw = array_values(array_filter($raw, static fn (string $u): bool => $u !== '-'));
        if (($fromStdin || $raw === []) && is_resource($stdin) && ($fromStdin || !(function_exists('posix_isatty') && @posix_isatty($stdin)))) {
            array_push($raw, ...self::lines($stdin));
        }
        if ($raw === []) {
            throw new UsageError('no URL given (crawl <url>..., -i urls.txt, or pipe URLs on stdin)');
        }
        $urls = [];
        foreach ($raw as $url) {
            $url = trim($url);
            if (!str_starts_with($url, 'raw:') && preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) !== 1) {
                if (is_file($url)) {
                    $url = 'raw:' . file_get_contents($url);
                } else {
                    $url = 'https://' . $url;
                }
            }
            $urls[$url] = true;
        }
        return array_keys($urls);
    }

    /**
     * @param resource $fh
     * @return list<string>
     */
    private static function lines($fh): array
    {
        $out = [];
        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') {
                $out[] = $line;
            }
        }
        return $out;
    }
}
