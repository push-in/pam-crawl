<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Cli;

use Pam\Crawl\Api\Value;
use Pam\Crawl\Api\Yaml;
use Pam\Crawl\Cache\CacheMode;
use Pam\Crawl\Cli\Args;
use Pam\Crawl\Cli\CrawlCommand;
use Pam\Crawl\Cli\Output;
use Pam\Crawl\Cli\UsageError;
use Pam\Crawl\Content\Bm25Filter;
use Pam\Crawl\Content\PruningFilter;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    private const string HTML = 'raw:<html><head><title>T</title></head><body><nav>menu</nav><article><h1>Hello</h1><p>A long enough paragraph about crawling the web quickly with PHP.</p><a href="https://example.com/x">x</a></article></body></html>';

    public function testArgsParsesLongShortEqualsListsAndNegation(): void
    {
        $spec = ['output' => [Args::VALUE, ['-o'], 'all'], 'only' => [Args::LIST, []], 'verbose' => [Args::FLAG, ['-v']],
            'bypass-cache' => [Args::FLAG, ['-bc']], 'json-extract' => [Args::OPTIONAL, ['-j']], 'robots' => [Args::FLAG, []]];
        $a = Args::parse(['a.com', '-omd', '--only=/docs/*', '--only', '/api/*', '-v', '-bc', '--no-robots', '--', '-literal'], $spec);
        self::assertSame(['a.com', '-literal'], $a->positional);
        self::assertSame('md', $a->get('output'));
        self::assertSame(['/docs/*', '/api/*'], $a->list('only'));
        self::assertTrue($a->has('verbose'));
        self::assertTrue($a->has('bypass-cache'));
        self::assertFalse($a->has('robots'));
        self::assertNull($a->get('json-extract'));
    }

    public function testOptionalValueStopsAtUrlsAndOptions(): void
    {
        $spec = ['json-extract' => [Args::OPTIONAL, ['-j']], 'verbose' => [Args::FLAG, ['-v']]];
        self::assertSame('', Args::parse(['-j', 'https://x.com'], $spec)->get('json-extract'));
        self::assertSame('', Args::parse(['-j', '-v'], $spec)->get('json-extract'));
        self::assertSame('prices', Args::parse(['-j', 'prices', 'https://x.com'], $spec)->get('json-extract'));
        self::assertSame('a b', Args::parse(['--json-extract=a b'], $spec)->get('json-extract'));
    }

    public function testArgsErrors(): void
    {
        $this->expectException(UsageError::class);
        Args::parse(['--nope'], ['output' => [Args::VALUE, ['-o']]]);
    }

    public function testMissingValueIsUsageError(): void
    {
        $this->expectException(UsageError::class);
        Args::parse(['-o'], ['output' => [Args::VALUE, ['-o']]]);
    }

    public function testKeyValues(): void
    {
        self::assertSame(
            ['css_selector' => 'main, article', 'word_count_threshold' => 10, 'exclude' => [1, 2], 'robots' => true, 'q' => 'a,b'],
            Value::keyValues('css_selector="main, article",word_count_threshold=10,exclude=[1,2],robots=true,q=\'a,b\''),
        );
    }

    public function testCrawlCommandMapsCrwlFlagsOntoCrawler(): void
    {
        $cmd = CrawlCommand::fromArgs([self::HTML, '-o', 'md-fit', '-c', 'css_selector=article,page_timeout=5000,wait_until=networkidle,bogus=1',
            '--concurrency', '7', '-H', 'X-Test: 1', '-A', 'Bot/1', '-f', 'bm25', '--query', 'crawling']);
        $o = $cmd->crawler->options();
        self::assertSame('md-fit', $cmd->output);
        self::assertSame('article', $o->selector);
        self::assertSame(5.0, $o->timeout);
        self::assertSame(7, $o->concurrency);
        self::assertSame('1', $o->headers['X-Test']);
        self::assertSame('Bot/1', $o->userAgent);
        self::assertInstanceOf(Bm25Filter::class, $cmd->fit);
        self::assertSame(['bogus'], $cmd->ignored, 'browser-only keys are silent, unknown keys are reported');
        self::assertFalse($cmd->deep);
    }

    public function testC4aFlagCompilesScriptIntoPageJs(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'c4a');
        self::assertIsString($file);
        try {
            file_put_contents($file, "WAIT 1\nCLICK `#more`");
            $cmd = CrawlCommand::fromArgs(['https://example.com', '--c4a', $file]);
            $js = $cmd->crawler->options()->render->js;
            self::assertCount(2, $js);
            self::assertSame('await new Promise(r=>setTimeout(r,1.0*1000));', $js[0]);
            self::assertStringContainsString("document.querySelector('#more')", $js[1]);

            file_put_contents($file, "WAIT 1\nCLICK button.more");
            try {
                CrawlCommand::fromArgs(['https://example.com', '--c4a', $file]);
                self::fail('expected UsageError');
            } catch (UsageError $e) {
                self::assertStringContainsString('[E006]', $e->getMessage());
                self::assertStringContainsString('Line 2, Column 7', $e->getMessage());
            }
        } finally {
            @unlink($file);
        }
        $this->expectException(UsageError::class);
        CrawlCommand::fromArgs(['https://example.com', '--c4a', '/nonexistent/x.c4a']);
    }

    public function testDeepCrawlAndCacheFlags(): void
    {
        $cmd = CrawlCommand::fromArgs(['https://example.com', '--deep-crawl', 'dfs', '--max-pages', '5', '--only', '/docs/*', '--cache', '/tmp/x.sqlite', '--bypass-cache']);
        self::assertTrue($cmd->deep);
        self::assertSame('/tmp/x.sqlite', $cmd->crawler->options()->cachePath);
        self::assertSame(CacheMode::Bypass, $cmd->crawler->options()->cacheMode);
    }

    public function testUrlsFromStdinAndSchemeDefault(): void
    {
        $in = fopen('php://memory', 'r+');
        fwrite($in, "# comment\nexample.com\nhttps://example.org/a\n\nexample.com\n");
        rewind($in);
        $cmd = CrawlCommand::fromArgs(['-o', 'jsonl'], $in);
        self::assertSame(['https://example.com', 'https://example.org/a'], $cmd->urls);
    }

    public function testValidationErrors(): void
    {
        foreach ([['https://a.com', '-o', 'pdf'], ['https://a.com', '-o', 'json'], ['https://a.com', '--deep-crawl', 'zig'], ['https://a.com', '-f', 'magic'], ['https://a.com', '-c', 'novalue']] as $argv) {
            try {
                CrawlCommand::fromArgs($argv);
                self::fail('expected UsageError for ' . implode(' ', $argv));
            } catch (UsageError) {
                self::assertTrue(true);
            }
        }
    }

    public function testRunsOfflineOnRawHtmlAndStreamsMarkdown(): void
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = CrawlCommand::fromArgs([self::HTML, '-o', 'md'])->run(new Output($out, $err));
        rewind($out);
        self::assertSame(0, $code);
        self::assertStringContainsString('# Hello', stream_get_contents($out));
    }

    public function testRunsAllAsJsonArrayForSeveralUrls(): void
    {
        $out = fopen('php://memory', 'w+');
        $code = CrawlCommand::fromArgs([self::HTML, str_replace('Hello', 'World', self::HTML), '-f', 'pruning'])->run(new Output($out, fopen('php://memory', 'w+')));
        rewind($out);
        $data = json_decode(stream_get_contents($out), true);
        self::assertSame(0, $code);
        self::assertCount(2, $data);
        self::assertArrayHasKey('fit_markdown', $data[0]['markdown']);
    }

    public function testFilterSpecFromYamlFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'flt') . '.yml';
        file_put_contents($file, "type: PruningContentFilter\nparams:\n  threshold: 0.5\n");
        try {
            self::assertInstanceOf(PruningFilter::class, CrawlCommand::fromArgs(['https://a.com', '-f', $file])->fit);
        } finally {
            unlink($file);
        }
    }

    public function testYamlSubset(): void
    {
        $data = Yaml::subset("type: json-css\nparams:\n  schema:\n    baseSelector: \"div.item\" # c\n    fields:\n      - name: title\n        selector: h2\n      - name: n\n        type: number\n    tags: [a, b]\n");
        self::assertSame('div.item', $data['params']['schema']['baseSelector']);
        self::assertSame([['name' => 'title', 'selector' => 'h2'], ['name' => 'n', 'type' => 'number']], $data['params']['schema']['fields']);
        self::assertSame(['a', 'b'], $data['params']['schema']['tags']);
    }
}
