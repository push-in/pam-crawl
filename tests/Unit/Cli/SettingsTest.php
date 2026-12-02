<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Cli;

use Pam\Crawl\Cli\Args;
use Pam\Crawl\Cli\CrawlCommand;
use Pam\Crawl\Cli\Paths;
use Pam\Crawl\Cli\UsageError;
use Pam\Crawl\Cli\UserSettings;
use PHPUnit\Framework\TestCase;

/** `crawl config`, `crawl examples`, browser-command delegation and browser crawl flags (no browser launched). */
final class SettingsTest extends TestCase
{
    private string $dir;
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (['CRAWL_CONFIG_FILE', 'CRAWL_LLM_PROVIDER', 'CRAWL_LLM_TOKEN', 'PAM_TEST_LLM_KEY', 'XDG_DATA_HOME'] as $name) {
            $this->env[$name] = getenv($name);
        }
        $this->dir = sys_get_temp_dir() . '/pam-crawl-settings-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testSetGetMaskAndPersist(): void
    {
        $file = $this->dir . '/cfg/config.json';
        $s = UserSettings::load($file);
        self::assertFalse($s->bool('VERBOSE'));
        self::assertSame('bypass', $s->get('CACHE_MODE'));
        self::assertTrue($s->set('verbose', 'yes'));
        self::assertSame('use', $s->set('cache-mode', 'use'));
        $s->set('DEFAULT_LLM_PROVIDER_TOKEN', 'sk-abcdefghijklmnopqrstuvwxyz');
        self::assertSame(0600, fileperms($file) & 0777);
        $again = UserSettings::load($file);
        self::assertTrue($again->bool('VERBOSE'));
        self::assertSame('use', $again->string('CACHE_MODE'));
        self::assertSame('sk-a…(29 chars)', $again->display('DEFAULT_LLM_PROVIDER_TOKEN'));
        self::assertStringNotContainsString('qrstuv', $again->display('DEFAULT_LLM_PROVIDER_TOKEN'));
        $again->unset('VERBOSE');
        self::assertFalse(UserSettings::load($file)->bool('VERBOSE'));
        self::assertFalse(UserSettings::load($file)->isSet('VERBOSE'));
    }

    public function testValidation(): void
    {
        $s = UserSettings::load($this->dir . '/c.json');
        foreach ([['NOPE', 'x'], ['VERBOSE', 'maybe'], ['CACHE_MODE', 'sometimes']] as [$k, $v]) {
            try {
                $s->set($k, $v);
                self::fail("{$k}={$v} accepted");
            } catch (UsageError) {
            }
        }
        self::assertFileDoesNotExist($this->dir . '/c.json');
    }

    public function testEnvReferenceTokenAndLlmEnv(): void
    {
        $s = UserSettings::load($this->dir . '/c.json');
        $s->set('DEFAULT_LLM_PROVIDER', 'ollama/qwen2.5:7b');
        $s->set('DEFAULT_LLM_PROVIDER_TOKEN', 'env:PAM_TEST_LLM_KEY');
        self::assertSame('env:PAM_TEST_LLM_KEY', $s->display('DEFAULT_LLM_PROVIDER_TOKEN'));
        self::assertNull($s->llmToken());
        putenv('PAM_TEST_LLM_KEY=token-from-env');
        self::assertSame('token-from-env', $s->llmToken());
        putenv('CRAWL_LLM_PROVIDER');
        putenv('CRAWL_LLM_TOKEN');
        $s->applyLlmEnv();
        self::assertSame('ollama/qwen2.5:7b', getenv('CRAWL_LLM_PROVIDER'));
        self::assertSame('token-from-env', getenv('CRAWL_LLM_TOKEN'));
        putenv('CRAWL_LLM_PROVIDER=openai/explicit');
        $s->applyLlmEnv();
        self::assertSame('openai/explicit', getenv('CRAWL_LLM_PROVIDER'), 'explicit environment wins');
    }

    public function testSettingsAreCrawlDefaults(): void
    {
        $file = $this->dir . '/c.json';
        putenv('CRAWL_CONFIG_FILE=' . $file);
        $s = UserSettings::load();
        $s->set('VERBOSE', 'true');
        $s->set('JSON_ENSURE_ASCII', 'true');
        $s->set('USER_AGENT_MODE', 'mobile');
        $s->set('CACHE_MODE', 'refresh');
        $cmd = CrawlCommand::fromArgs(['raw:<p>x</p>']);
        self::assertTrue($cmd->verbose);
        self::assertTrue($cmd->ascii);
        self::assertStringContainsString('Mobile', (string) $cmd->crawler->options()->userAgent);
        self::assertNotNull($cmd->crawler->options()->cachePath);
        $flags = CrawlCommand::fromArgs(['raw:<p>x</p>', '--no-verbose', '-A', 'MyBot/1']);
        self::assertFalse($flags->verbose);
        self::assertSame('MyBot/1', $flags->crawler->options()->userAgent);
    }

    public function testBrowserFlags(): void
    {
        $settings = UserSettings::load($this->dir . '/none.json');
        $options = ['css_selector' => 'main'];
        self::assertNull(CrawlCommand::browserSettings(Args::parse([], CrawlCommand::spec()), $options, $settings));
        $options = ['browser_mode' => 'builtin', 'css_selector' => 'main'];
        try {
            CrawlCommand::browserSettings(Args::parse([], CrawlCommand::spec()), $options, $settings);
            self::fail('rendering without the plugin must be a usage error');
        } catch (UsageError $e) {
            self::assertStringContainsString('pam-crawl-browser', $e->getMessage());
        }
        self::assertSame(['css_selector' => 'main'], $options, 'browser keys are consumed');
        $this->expectException(UsageError::class);
        CrawlCommand::fromArgs(['https://example.com', '--render']);
    }

    public function testProfilePaths(): void
    {
        putenv('XDG_DATA_HOME=' . $this->dir);
        self::assertSame($this->dir . '/pam-crawl/profiles', Paths::profilesDir());
        mkdir($this->dir . '/pam-crawl/profiles/work', 0700, true);
        self::assertSame(realpath($this->dir . '/pam-crawl/profiles/work'), Paths::profile('work'));
        self::assertFalse(Paths::validProfileName('../etc'));
        try {
            Paths::profile('missing');
            self::fail('missing profile accepted');
        } catch (UsageError $e) {
            self::assertStringContainsString('crawl profiles create missing', $e->getMessage());
        }
        $this->expectException(UsageError::class);
        Paths::builtinCdpUrl();
    }

    public function testCommandsThroughTheBinary(): void
    {
        $env = ['CRAWL_CONFIG_FILE' => $this->dir . '/bin.json', 'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir];
        [$code, $out] = self::crawl(['config', 'set', 'DEFAULT_LLM_PROVIDER_TOKEN', 'sk-secret-value-1234567890'], $env);
        self::assertSame(0, $code);
        self::assertStringNotContainsString('secret-value', $out);
        self::assertStringContainsString('prefer env:VARIABLE', $out);
        [$code, $out] = self::crawl(['config', 'list'], $env);
        self::assertSame(0, $code);
        self::assertStringContainsString('CACHE_MODE', $out);
        self::assertStringNotContainsString('secret-value', $out);
        [, $out] = self::crawl(['config', 'get', 'cache_mode'], $env);
        self::assertSame("CACHE_MODE = bypass\n", $out);
        self::assertSame(2, self::crawl(['config', 'set', 'NOPE', '1'], $env)[0]);
        [$code, $out] = self::crawl(['examples'], $env);
        self::assertSame(0, $code);
        self::assertStringContainsString('crawl profiles create', $out);
        foreach (['browser', 'cdp', 'profiles', 'shrink'] as $command) {
            [$code, , $err] = self::crawl([$command, 'status'], $env);
            self::assertSame(2, $code, $command);
            self::assertStringContainsString('pushinbr/pam-crawl-browser', $err);
        }
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private static function crawl(array $args, array $env): array
    {
        $proc = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/bin/crawl', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }
}
