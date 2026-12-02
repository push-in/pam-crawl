<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Script;

use Pam\Crawl\Crawler;
use Pam\Crawl\Script\C4a;
use Pam\Crawl\Script\CompileError;
use Pam\Crawl\Script\Compiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C4A-Script compiler. The golden file holds crawl4ai's own output (c4a_compile.C4ACompiler.compile()
 * to_dict(), generated once from the Python reference): JavaScript must be byte-identical and errors
 * must carry the same code, location, context and suggestions. Only the terminal list after
 * "Expected:" is normalized, since Lark prints it from an unordered set.
 */
final class C4aTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../fixtures/c4a';

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function golden(): iterable
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURES . '/golden.json'), true);
        self::assertIsArray($cases);
        foreach ($cases as $i => $case) {
            self::assertIsArray($case);
            self::assertIsString($case['script']);
            self::assertIsArray($case['expected']);
            yield sprintf('#%02d %s', $i, substr(str_replace("\n", '\n', $case['script']), 0, 40)) => [$case['script'], $case['expected']];
        }
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('golden')]
    public function testMatchesCrawl4aiOutput(string $script, array $expected): void
    {
        $root = (string) realpath(self::FIXTURES);
        $actual = C4a::compile($script, $root)->toArray();
        $json = (string) json_encode($actual, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $actual = json_decode(str_replace($root, '{root}', $json), true);
        self::assertIsArray($actual);
        foreach ($actual['errors'] as $k => $error) {
            self::assertIsArray($error);
            $actual['errors'][$k]['message'] = preg_replace('/\. Expected: .*/s', '. Expected: ...', (string) $error['message']);
        }
        self::assertSame($expected, $actual);
    }

    public function testCrawl4aiDemoScript(): void
    {
        $result = C4a::compile(<<<'C4A'
            # quick sanity demo
            PROC login
              SET `input[name="username"]` $user
              SET `input[name="password"]` $pass
              CLICK `button.submit`
            ENDPROC

            SETVAR user = "tom@crawl4ai.com"
            SETVAR pass = "hunter2"

            GO https://example.com/login
            WAIT `input[name="username"]` 10
            login
            WAIT 3
            EVAL `console.log('logged in')`
            C4A);
        self::assertTrue($result->success);
        self::assertSame(['lineCount' => 15, 'statementCount' => 7], $result->metadata);
        $js = $result->js();
        self::assertSame("window.location.href = 'https://example.com/login';", $js[0]);
        self::assertStringContainsString("el.value = 'tom@crawl4ai.com';", $js[2]);
        self::assertStringContainsString("el.value = 'hunter2';", $js[3]);
        self::assertSame('await new Promise(r=>setTimeout(r,3.0*1000));', $js[5]);
        self::assertSame("(()=>{\n  try {\n    console.log('logged in');\n  } catch (e) {\n    console.error('C4A-Script EVAL error:', e);\n  }\n})();", $js[6]);
        self::assertSame('✓ Compilation successful - 7 statements generated', (string) $result);
    }

    public function testErrorCodesLocationsAndSuggestions(): void
    {
        $e = C4a::compile("GO https://x.com\nIF (EXISTS `.btn`) CLICK `.btn`")->firstError();
        self::assertNotNull($e);
        self::assertSame(['E001', 2, 20], [$e->code, $e->line, $e->column]);
        self::assertSame('IF (EXISTS `.btn`) THEN CLICK `.btn`', $e->suggestions[0]->fix);
        self::assertSame('GO https://x.com', $e->lineBefore);
        self::assertStringContainsString("Syntax Error [E001]\n", $e->formattedMessage());
        self::assertStringContainsString('    2 | IF (EXISTS', $e->formattedMessage());
        self::assertSame("Line 2: Missing 'THEN' keyword after IF condition", $e->simpleMessage());

        $codes = [
            "PROC foo\n  CLICK `a`" => 'E004',
            'IF (EXISTS `.a` THEN CLICK `.a`' => 'E002',
            'REPEAT (CLICK `.a` 3)' => 'E003',
            "WAIT 1\nlogin" => 'E005',
            'CLICK button.submit' => 'E006',
            'CLICK .btn' => 'E006',
            'GO example.com' => 'E999',
        ];
        foreach ($codes as $script => $code) {
            self::assertSame($code, C4a::compile($script)->firstError()?->code, $script);
        }
        $undefined = C4a::compile("WAIT 1\nlogin")->firstError();
        self::assertNotNull($undefined);
        self::assertSame(['runtime', 2, 1], [$undefined->type->value, $undefined->line, $undefined->column]);
        self::assertSame("PROC login\n  # commands here\nENDPROC", $undefined->suggestions[0]->fix);
        self::assertSame('`button`', C4a::compile('CLICK button.submit')->firstError()?->suggestions[0]->fix);
        self::assertSame('CLICK `.btn`', C4a::compile('CLICK .btn')->firstError()?->suggestions[0]->fix);
    }

    public function testValidateListInputAndFiles(): void
    {
        self::assertTrue(C4a::validate(['GO https://example.com', 'SCROLL DOWN 300'])->valid);
        $invalid = C4a::validate('CLICK');
        self::assertFalse($invalid->valid);
        self::assertSame('E004', $invalid->firstError()?->code);

        $missing = C4a::compileFile('/nonexistent/script.c4a');
        self::assertSame('E100', $missing->firstError()?->code);

        $dir = sys_get_temp_dir() . '/c4a-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("$dir/lib.c4a", "PROC accept\n  CLICK `#ok`\nENDPROC");
            file_put_contents("$dir/main.c4a", "USE \"lib.c4a\"\naccept");
            $result = C4a::compileFile("$dir/main.c4a");
            self::assertTrue($result->success, $result->toJson());
            self::assertStringContainsString("document.querySelector('#ok')", $result->js()[0]);
            self::assertFalse(C4a::compileFile("$dir/main.c4a", includes: false)->success);
        } finally {
            @unlink("$dir/lib.c4a");
            @unlink("$dir/main.c4a");
            @rmdir($dir);
        }
    }

    public function testResultSerialization(): void
    {
        $data = json_decode(C4a::compile('CLICK')->toJson(), true);
        self::assertIsArray($data);
        self::assertFalse($data['success']);
        self::assertNull($data['jsCode']);
        self::assertSame(['line' => 1, 'column' => 1, 'endLine' => null, 'endColumn' => null], $data['errors'][0]['location']);
        self::assertSame(['start' => 0, 'length' => 1], $data['errors'][0]['context']['marker']);
        self::assertSame(['lineCount' => 1], $data['metadata']);
    }

    public function testCrawlerScriptAppendsJavaScript(): void
    {
        $crawler = (new Crawler(['https://example.com']))->js('console.log(1)')->script("SCROLL DOWN 200\nPRESS Enter");
        self::assertSame([
            'console.log(1)',
            'window.scrollBy(0,200);',
            "document.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true}));document.dispatchEvent(new KeyboardEvent('keyup',{key:'Enter',bubbles:true}));",
        ], $crawler->options()->render->js);
        self::assertTrue($crawler->options()->render->requiresBrowser());

        try {
            (new Crawler(['https://example.com']))->script("WAIT 1\nIF (EXISTS `.a`) CLICK `.a`");
            self::fail('expected CompileError');
        } catch (CompileError $e) {
            self::assertInstanceOf(\InvalidArgumentException::class, $e);
            self::assertSame(2, $e->error()?->line);
            self::assertStringContainsString("[E001] at line 2, column 18: Missing 'THEN' keyword after IF condition", $e->getMessage());
            self::assertStringContainsString('IF (EXISTS `.a`) THEN CLICK `.a`', $e->getMessage());
        }
    }

    public function testPythonHelpers(): void
    {
        self::assertSame(['3.0', '0.5', '1e+20', '0.0001', '1e-05', '123456789.125', '1.1', '1000000000000000.0'],
            array_map(Compiler::pyFloat(...), [3.0, 0.5, 1e20, 0.0001, 0.00001, 123456789.125, 1.10, 1e15]));
        self::assertSame("a\n  b\n", Compiler::dedent("    a\n      b\n"));
        self::assertSame("\na\n\nb", Compiler::dedent("\n  a\n   \n  b"));
    }
}
