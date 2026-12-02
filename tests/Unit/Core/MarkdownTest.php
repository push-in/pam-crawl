<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Crawl;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private static function md(string $html, string $base = 'https://example.com/docs/page'): string
    {
        return Crawl::html('<html><body>' . $html . '</body></html>', $base)->get()->markdown->raw;
    }

    public function testHeadingsParagraphsAndEmphasis(): void
    {
        self::assertSame("# Title\n\nHello **bold** and *it* text.", self::md('<h1>Title</h1><p>Hello <b>bold</b> and <i>it</i> text.</p>'));
    }

    public function testLinksResolveAgainstBase(): void
    {
        self::assertSame('[Next](https://example.com/docs/next "Go") and [Up](https://example.com/up)',
            self::md('<p><a href="next" title="Go">Next</a> and <a href="../up">Up</a></p>'));
    }

    public function testCitations(): void
    {
        $page = Crawl::html('<p><a href="/a">A</a> then <a href="/b">B</a> then <a href="/a">A again</a></p>', 'https://x.io/')->get();
        self::assertSame('A⟨1⟩ then B⟨2⟩ then A again⟨1⟩', $page->markdown->withCitations);
        self::assertStringContainsString('⟨2⟩ https://x.io/b', $page->markdown->references);
    }

    public function testNestedListsAndOrderedStart(): void
    {
        $md = self::md('<ol start="3"><li>three</li><li>four<ul><li>sub</li></ul></li></ol>');
        self::assertStringContainsString("3. three\n4. four", $md);
        self::assertStringContainsString('   - sub', $md);
    }

    public function testCodeBlocksKeepLanguageAndWhitespace(): void
    {
        $md = self::md('<pre><code class="language-php">if ($a) {
    echo 1;
}</code></pre><p>Use <code>foo()</code>.</p>');
        self::assertStringContainsString("```php\nif (\$a) {\n    echo 1;\n}\n```", $md);
        self::assertStringContainsString('Use `foo()`.', $md);
    }

    public function testTablesBecomeGfm(): void
    {
        $md = self::md('<table><tr><th>Name</th><th>Qty</th></tr><tr><td>a|b</td><td>2</td></tr></table>');
        self::assertSame("| Name | Qty |\n| --- | --- |\n| a\\|b | 2 |", $md);
    }

    public function testSkipsScriptsHiddenAndForms(): void
    {
        $md = self::md('<p>keep</p><script>x()</script><div hidden>no</div><p style="display:none">no</p><form><input value="x"></form>');
        self::assertSame('keep', $md);
    }

    public function testImagesPreferLazySources(): void
    {
        self::assertSame('![Cat](https://example.com/img/cat.jpg)', self::md('<img alt="Cat" src="data:image/gif;base64,R0" data-src="/img/cat.jpg">'));
    }
}
