<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Pdf;

use Pam\Crawl\Pdf\Parser\CMap;
use Pam\Crawl\Pdf\Parser\Dict;
use Pam\Crawl\Pdf\Parser\Document;
use Pam\Crawl\Pdf\Parser\Filters;
use Pam\Crawl\Pdf\Parser\GlyphList;
use Pam\Crawl\Pdf\Parser\Keyword;
use Pam\Crawl\Pdf\Parser\Lexer;
use Pam\Crawl\Pdf\Parser\Name;
use Pam\Crawl\Pdf\Parser\Ref;
use Pam\Crawl\Pdf\PdfDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PdfParserTest extends TestCase
{
    private const string HELVETICA = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    /** One page, font /F1, optional extra resources; returns the PDF bytes. */
    private static function onePage(string $content, string $font = self::HELVETICA, string $mode = 'table', array $encrypt = [], ?string $info = null, string $extraRes = '', string $contentDict = ''): string
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $fontNum = $w->add($font);
        $contents = $w->stream($contentDict, $content);
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $fontNum . ' 0 R >> ' . $extraRes . ' >> /Contents ' . $contents . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        $infoNum = $info === null ? null : $w->add($info);
        return $w->build($catalog, $infoNum, $mode, $encrypt);
    }

    private static function php(string $bytes, string $password = '', int $maxPages = 2000): PdfDocument
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pdftest-');
        file_put_contents($path, $bytes);
        register_shutdown_function(static fn () => @unlink($path));
        return new PdfDocument($path, maxPages: $maxPages, engine: 'php', password: $password);
    }

    public function testWinAnsiTextAndLiteralEscapes(): void
    {
        $pdf = self::php(self::onePage("BT /F1 12 Tf 72 700 Td (Caf\\351 \\227 na\\357ve) Tj 0 -20 Td (a\\(b\\) \\\\ x\\\ny \\101\\102) Tj ET"));
        self::assertSame("Café — naïve\na(b) \\ xy AB", $pdf->text());
        self::assertSame('php', $pdf->engine());
    }

    public function testDifferencesEncodingWithGlyphNames(): void
    {
        $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Foo /FirstChar 65 /Widths [500 500 500 500 500 500]'
            . ' /Encoding << /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [65 /eacute /uni00E7 /fi /g67 /Omega /f_f_i.sc] >> >>';
        self::assertSame("éçfig\u{2126}ffi xyz", self::php(self::onePage('BT /F1 10 Tf 72 700 Td (ABCDEF xyz) Tj ET', $font))->text());
        // no /Encoding on a Type1 font: StandardEncoding (0x27 = quoteright)
        $std = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman >>';
        self::assertSame("it\u{2019}s", self::php(self::onePage("BT /F1 10 Tf 72 700 Td (it's) Tj ET", $std))->text());
    }

    public function testType0IdentityHWithToUnicode(): void
    {
        $cmap = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n/CMapName /Test def\n1 begincodespacerange <0000> <FFFF> endcodespacerange\n"
            . "4 beginbfchar <0001> <0048> <0002> <0069> <0003> <0020> <0005> <FB01> endbfchar\n"
            . "2 beginbfrange <0010> <0019> <0030> <0020> <0022> [<0041> <0042> <00430044>] endbfrange\nendcmap CMapName currentdict /CMap defineresource pop end end";
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $tu = $w->stream('/Filter /FlateDecode', (string) gzcompress($cmap));
        $font = $w->add('<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Noto /Encoding /Identity-H /ToUnicode ' . $tu . ' 0 R /DescendantFonts [<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Noto'
            . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 500 /W [1 [600 300] 16 25 550] >>] >>');
        $content = $w->stream('', 'BT /F1 12 Tf 72 700 Td <000100020003> Tj [<0010001100120013> -400 <0005>] TJ 0 -20 Td <002000210022> Tj ET');
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /Contents ' . $content . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        self::assertSame("Hi 0123 fi\nABCD", self::php($w->build($catalog))->text());
    }

    public function testObjectStreamsAndXrefStream(): void
    {
        $info = '<< /Title ' . PdfWriter::str('Packed') . ' /CreationDate ' . PdfWriter::str('D:20240102030405Z') . ' >>';
        $pdf = self::php(self::onePage('BT /F1 12 Tf 72 700 Td (Inside an object stream) Tj ET', mode: 'objstm', info: $info));
        self::assertSame('Inside an object stream', $pdf->text());
        self::assertSame('Packed', $pdf->info()['title'] ?? null);
        self::assertSame('2024-01-02T03:04:05Z', $pdf->info()['created'] ?? null);
        self::assertSame([], $pdf->warnings());
    }

    public function testPredictorCompressedXrefStream(): void
    {
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (Predicted xref) Tj ET', mode: 'xrefstream');
        self::assertStringContainsString('/Predictor 12', $bytes);
        $pdf = self::php($bytes);
        self::assertSame('Predicted xref', $pdf->text());
        self::assertSame([], $pdf->warnings());
    }

    public function testFilterChainsAcrossContentArray(): void
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $font = $w->add(self::HELVETICA);
        $parts = [
            $w->stream('/Filter [/ASCII85Decode /FlateDecode]', PdfWriter::ascii85((string) gzcompress('BT /F1 12 Tf 72 700 Td (alpha) Tj ET'))),
            $w->stream('/Filter /ASCIIHexDecode', strtoupper(bin2hex('BT /F1 12 Tf 72 680 Td (beta) Tj ET')) . '>'),
            $w->stream('/Filter /LZWDecode', PdfWriter::lzw('BT /F1 12 Tf 72 660 Td (gamma) Tj ET')),
            $w->stream('/Filter /RunLengthDecode', chr(strlen($rl = 'BT /F1 12 Tf 72 640 Td (delta) Tj ET') - 1) . $rl . "\x80"),
            $w->stream('/Filter /Fl /DecodeParms << /Predictor 2 /Colors 1 /Columns 4 /BitsPerComponent 8 >>', (string) gzcompress(self::tiffPredict('BT /F1 12 Tf 72 620 Td (eps) Tj ET', 4))),
        ];
        $refs = implode(' ', array_map(static fn (int $n): string => $n . ' 0 R', $parts));
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /Contents [' . $refs . '] >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        self::assertSame("alpha\nbeta\ngamma\ndelta\neps", self::php($w->build($catalog))->text());
    }

    private static function tiffPredict(string $data, int $columns): string
    {
        $out = '';
        foreach (str_split($data, $columns) as $row) {
            $prev = 0;
            for ($i = 0; $i < strlen($row); $i++) {
                $out .= chr((ord($row[$i]) - $prev) & 0xFF);
                $prev = ord($row[$i]);
            }
        }
        return $out;
    }

    public function testFormXObjectsAreRecursedWithOwnResources(): void
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $font = $w->add(self::HELVETICA);
        $courier = $w->add('<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>');
        $inner = $w->stream('/Type /XObject /Subtype /Form /BBox [0 0 500 100] /Resources << /Font << /FX ' . $courier . ' 0 R >> >>', 'BT /FX 10 Tf 0 0 Td (nested form) Tj ET');
        $form = $w->stream('/Type /XObject /Subtype /Form /BBox [0 0 500 100] /Matrix [1 0 0 1 0 -40] /Resources << /Font << /F9 ' . $courier . ' 0 R >> /XObject << /In ' . $inner . ' 0 R >> >>',
            'BT /F9 10 Tf 0 0 Td (inside form) Tj ET q 1 0 0 1 0 -20 cm /In Do Q /Self Do');
        $content = $w->stream('', 'BT /F1 12 Tf 72 700 Td (outside) Tj ET q 1 0 0 1 72 690 cm /Fm1 Do Q BT /F1 12 Tf 72 560 Td (after) Tj ET');
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> /XObject << /Fm1 ' . $form . ' 0 R >> >> /Contents ' . $content . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        self::assertSame("outside\n\ninside form\n\nnested form\n\nafter", self::php($w->build($catalog))->text());
    }

    public function testPageTreeOrderAndInheritance(): void
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $root = $w->reserve();
        $mid = $w->reserve();
        $font = $w->add(self::HELVETICA);
        $mk = static function (string $text, int $parent, string $extra = '') use ($w): int {
            $c = $w->stream('', 'BT /F1 12 Tf 72 700 Td (' . $text . ') Tj ET');
            return $w->add('<< /Type /Page /Parent ' . $parent . ' 0 R /Contents ' . $c . ' 0 R' . $extra . ' >>');
        };
        $p3 = $mk('third', $root);
        $p2 = $mk('second', $mid, ' /Rotate 90');
        $p1 = $mk('first', $mid);
        $w->add('<< /Type /Pages /Parent ' . $root . ' 0 R /Kids [' . $p1 . ' 0 R ' . $p2 . ' 0 R] /Count 2 /MediaBox [0 0 300 400] >>', $mid);
        $w->add('<< /Type /Pages /Kids [' . $mid . ' 0 R ' . $p3 . ' 0 R] /Count 3 /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /MediaBox [0 0 612 792] >>', $root);
        $w->add('<< /Type /Catalog /Pages ' . $root . ' 0 R >>', $catalog);
        $pdf = self::php($w->build($catalog));
        self::assertSame(['first', 'second', 'third'], $pdf->pages());
        $info = $pdf->info();
        self::assertSame('3', $info['pages']);
        self::assertSame('300 x 400 pts', $info['page_size']);
        $doc = $pdf->document();
        self::assertNotNull($doc);
        self::assertSame(90, $doc->pages()[1]->rotate);
        self::assertSame([], iterator_to_array(self::php($w->build($catalog), maxPages: 0)->lazyPages()));
        $limited = self::php($w->build($catalog), maxPages: 2);
        self::assertSame(['first', 'second'], $limited->pages());
        self::assertTrue($limited->truncated());
        self::assertSame([[1 => 'first', 2 => 'second'], [3 => 'third']], iterator_to_array(self::php($w->build($catalog))->batches(2)));
    }

    public function testReadingOrderKerningAndWordGaps(): void
    {
        $content = "BT /F1 12 Tf 72 680 Td (second line) Tj ET\n"
            . "BT /F1 12 Tf 72 700 Td [(Ke) 20 (rn) -350 (ed)] TJ ET\n"
            . "BT /F1 12 Tf 140 700 Td (tail) Tj ET\n"
            . "BT /F1 12 Tf 1 0 0 1 72 600 Tm (W) Tj 1 0 0 1 82.5 600 Tm (o) Tj 1 0 0 1 89.2 600 Tm (rd) Tj ET\n"
            . "BT /F1 12 Tf 14 TL 72 560 Td (one) Tj T* (two) Tj 0 Tw 2 Tc (three) ' ET";
        self::assertSame("Kern ed tail\nsecond line\n\nWord\n\none\ntwo\nthree", self::php(self::onePage($content))->text());
    }

    public function testWideCharacterSpacingSeparatesWords(): void
    {
        // Ghostscript/groff style: words spaced with Tc, cancelled inside words by TJ adjustments
        $content = 'BT /F1 10 Tf 72 700 Td (cop) Tj 2.5 Tc [(yi) 250 (tt) 250 (os) 250] TJ 0 Tc (tdout.) Tj ET';
        self::assertSame('copy it to stdout.', self::php(self::onePage($content))->text());
    }

    public function testType3FontWithFontMatrix(): void
    {
        $font = '<< /Type /Font /Subtype /Type3 /FontBBox [0 0 100 100] /FontMatrix [0.01 0 0 0.01 0 0] /CharProcs << /a 9 0 R >>'
            . ' /Encoding << /Type /Encoding /Differences [1 /T /y /p /e /three /space] >> /FirstChar 1 /LastChar 6 /Widths [60 50 50 50 50 25] /Resources << >> >>';
        self::assertSame('Type3 Type', self::php(self::onePage('BT /F1 12 Tf 72 700 Td <010203040506> Tj [<01020304>] TJ ET', $font))->text());
    }

    public function testLinksIgnoreInternalDestinations(): void
    {
        $annots = '/Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 10 10] /A << /S /URI /URI (https://example.com/a?b=1) >> >>'
            . ' << /Type /Annot /Subtype /Link /Rect [0 0 10 10] /Dest [3 0 R /XYZ 0 0 0] >>'
            . ' << /Type /Annot /Subtype /Link /Rect [0 0 10 10] /A << /S /GoTo /D (sec1) >> >>]';
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $c = $w->stream('', 'BT /F1 12 Tf 72 700 Td (linked) Tj ET');
        $font = $w->add(self::HELVETICA);
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /Contents ' . $c . ' 0 R ' . $annots . ' >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        $pdf = self::php($w->build($catalog));
        self::assertSame(['https://example.com/a?b=1'], $pdf->links());
        self::assertStringContainsString("## Links\n\n- <https://example.com/a?b=1>", $pdf->markdown());
    }

    public function testMetadataDatesUtf16AndXmpFallback(): void
    {
        $xmp = '<?xpacket begin=""?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description dc:format="application/pdf" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:pdf="http://ns.adobe.com/pdf/1.3/" pdf:Keywords="a, b">'
            . '<dc:creator><rdf:Seq><rdf:li>Ana Souza</rdf:li><rdf:li>Bo &amp; Co</rdf:li></rdf:Seq></dc:creator>'
            . '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">XMP title</rdf:li></rdf:Alt></dc:title></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $meta = $w->stream('/Type /Metadata /Subtype /XML', $xmp);
        $c = $w->stream('', 'BT /F1 12 Tf 72 700 Td (meta) Tj ET');
        $font = $w->add(self::HELVETICA);
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /Contents ' . $c . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R /Metadata ' . $meta . ' 0 R >>', $catalog);
        $info = $w->add('<< /Title ' . PdfWriter::str("\xFE\xFF" . mb_convert_encoding('Título ✓', 'UTF-16BE', 'UTF-8')) . " /Producer (Writer \\(test\\)) /CreationDate (D:20240102030405+02'00') /ModDate (D:20231231235959Z) >>");
        $pdf = self::php($w->build($catalog, $info));
        $i = $pdf->info();
        self::assertSame('Título ✓', $i['title']);
        self::assertSame('Writer (test)', $i['producer']);
        self::assertSame('2024-01-02T03:04:05+02:00', $i['created']);
        self::assertSame('2023-12-31T23:59:59Z', $i['modified']);
        self::assertSame('Ana Souza, Bo & Co', $i['author']);
        self::assertSame('a, b', $i['keywords']);
        self::assertSame('no', $i['encrypted']);
        self::assertSame('1.7', $i['pdf_version']);
        self::assertStringStartsWith("# Título ✓\n\n## Page 1\n\nmeta", $pdf->markdown());
    }

    public function testPdfDateParsing(): void
    {
        self::assertSame('2001-01-01T00:00:00', Document::date('D:2001'));
        self::assertSame('2019-05-06T07:08:09-03:30', Document::date("D:20190506070809-03'30'"));
        self::assertSame('2019-05-06T07:08:09+05:00', Document::date("D:20190506070809+05'"));
        self::assertNull(Document::date('yesterday'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function ciphers(): iterable
    {
        yield 'RC4 128 (R3)' => ['rc4'];
        yield 'AES-128 (R4)' => ['aes128'];
        yield 'AES-256 (R6)' => ['aes256'];
    }

    #[DataProvider('ciphers')]
    public function testEncryptedWithEmptyUserPassword(string $cipher): void
    {
        $info = '<< /Title ' . PdfWriter::str('Secret title') . ' >>';
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (Encrypted text) Tj ET', encrypt: ['mode' => $cipher], info: $info);
        $pdf = self::php($bytes);
        self::assertSame('Encrypted text', $pdf->text());
        self::assertSame('Secret title', $pdf->info()['title'] ?? null);
        self::assertStringStartsWith('yes', $pdf->info()['encrypted']);
        self::assertStringNotContainsString('Encrypted text', $bytes);
    }

    public function testGhostscriptOwnerPasswordOnlyFixtures(): void
    {
        // produced by Ghostscript's own security handler (owner password "owner", empty user password)
        $dir = dirname(__DIR__, 2) . '/fixtures/pdf/';
        foreach (['gs-rc4-128.pdf' => ['Ghostscript RC4 128', 'R3'], 'gs-rc4-40.pdf' => ['Ghostscript RC4 40', 'R2']] as $file => [$text, $rev]) {
            $pdf = new PdfDocument($dir . $file, engine: 'php');
            self::assertSame($text, $pdf->text());
            self::assertStringContainsString($rev, $pdf->info()['encrypted']);
        }
    }

    public function testUserPasswordRequiredAndOwnerPasswordAccepted(): void
    {
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (Locked) Tj ET', encrypt: ['mode' => 'rc4', 'user' => 'u-pass', 'owner' => 'o-pass']);
        $locked = self::php($bytes);
        self::assertSame([], $locked->pages());
        self::assertStringContainsString('password required', implode(' ', $locked->warnings()));
        self::assertSame('Locked', self::php($bytes, 'u-pass')->text());
        self::assertSame('Locked', self::php($bytes, 'o-pass')->text());
        $aes = self::onePage('BT /F1 12 Tf 72 700 Td (Locked256) Tj ET', encrypt: ['mode' => 'aes256', 'user' => 'u', 'owner' => 'o']);
        self::assertSame('Locked256', self::php($aes, 'o')->text());
    }

    public function testBrokenXrefIsRebuiltByScanning(): void
    {
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (Recovered) Tj ET', info: '<< /Title (T) >>');
        $broken = preg_replace('/startxref\s+\d+/', "startxref\n999999", $bytes);
        $pdf = self::php((string) $broken);
        self::assertSame('Recovered', $pdf->text());
        self::assertSame('T', $pdf->info()['title'] ?? null);
        self::assertStringContainsString('rebuilding', implode(' ', $pdf->warnings()));
        // shifted offsets (junk before the header) and a missing trailer/xref entirely
        self::assertSame('Recovered', self::php("garbage\n" . $bytes)->text());
        self::assertSame('Recovered', self::php((string) preg_replace('/xref.*$/s', '', $bytes))->text());
    }

    public function testIncrementalUpdateFollowsPrev(): void
    {
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (old text) Tj ET');
        // object 4 is the content stream in onePage(): catalog 1, pages 2, font 3, content 4, page 5
        $updated = PdfWriter::update($bytes, [4 => "<< /Length 33 >>\nstream\nBT /F1 12 Tf 72 700 Td (new) Tj ET\nendstream"], 1, 6);
        self::assertSame('new', self::php($updated)->text());
    }

    public function testIndirectStreamLength(): void
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $font = $w->add(self::HELVETICA);
        $data = 'BT /F1 12 Tf 72 700 Td (indirect length endstream) Tj ET';
        $len = $w->reserve();
        $content = $w->add("<< /Length {$len} 0 R >>\nstream\n{$data}\nendstream");
        $w->add((string) strlen($data), $len);
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ' . $font . ' 0 R >> >> /Contents ' . $content . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        self::assertSame('indirect length endstream', self::php($w->build($catalog))->text());
    }

    public function testResourceLimits(): void
    {
        $bomb = self::onePage((string) gzcompress(str_repeat(' ', 3_000_000) . 'BT /F1 12 Tf 72 700 Td (bomb) Tj ET'), contentDict: '/Filter /FlateDecode');
        self::assertLessThan(20_000, strlen($bomb));
        $path = (string) tempnam(sys_get_temp_dir(), 'pdftest-');
        file_put_contents($path, $bomb);
        $limited = new PdfDocument($path, engine: 'php', maxStreamBytes: 1_000_000);
        self::assertSame([''], $limited->pages());
        self::assertStringContainsString('exceeds 1000000 bytes', implode(' ', $limited->warnings()));
        self::assertSame('bomb', (new PdfDocument($path, engine: 'php'))->text());
        $small = new PdfDocument($path, engine: 'php', maxBytes: 1000);
        self::assertSame([], $small->pages());
        self::assertTrue($small->truncated());
        @unlink($path);
    }

    public function testImagesAreEnumeratedAndSaved(): void
    {
        $w = new PdfWriter();
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $rgb = '';
        for ($i = 0; $i < 72 * 36; $i++) {
            $rgb .= "\xFF\x00\x00";
        }
        $img = $w->stream('/Type /XObject /Subtype /Image /Width 72 /Height 36 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode', (string) gzcompress($rgb));
        $indexed = $w->stream('/Type /XObject /Subtype /Image /Width 4 /Height 1 /ColorSpace [/Indexed /DeviceRGB 1 <FF000000FF00>] /BitsPerComponent 1', "\xA0");
        $xo = '/Im1 ' . $img . ' 0 R /Im2 ' . $indexed . ' 0 R';
        $draw = 'q 72 0 0 36 100 100 cm /Im1 Do Q q 4 0 0 1 0 0 cm /Im2 Do Q';
        if (function_exists('imagejpeg')) {
            $gd = imagecreatetruecolor(8, 8);
            ob_start();
            imagejpeg($gd);
            $jpeg = (string) ob_get_clean();
            $j = $w->stream('/Type /XObject /Subtype /Image /Width 8 /Height 8 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', $jpeg);
            $xo .= ' /Im3 ' . $j . ' 0 R';
            $draw .= ' q 4 0 0 4 0 0 cm /Im3 Do Q';
        }
        $c = $w->stream('', $draw);
        $page = $w->add('<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 612 792] /Resources << /XObject << ' . $xo . ' >> >> /Contents ' . $c . ' 0 R >>');
        $w->add('<< /Type /Pages /Kids [' . $page . ' 0 R] /Count 1 >>', $pages);
        $w->add('<< /Type /Catalog /Pages ' . $pages . ' 0 R >>', $catalog);
        $pdf = self::php($w->build($catalog));
        $dir = sys_get_temp_dir() . '/pdfimg-' . bin2hex(random_bytes(4));
        $list = $pdf->imageInfo($dir);
        self::assertSame(['page' => 1, 'name' => 'Im1', 'width' => 72, 'height' => 36, 'bits_per_component' => 8, 'color_space' => 'DeviceRGB', 'filter' => 'FlateDecode', 'dpi' => 72, 'format' => 'png', 'path' => $dir . '/page_1_img_1.png'], $list[0]);
        $size = getimagesize($dir . '/page_1_img_1.png');
        self::assertSame([72, 36], [$size[0] ?? 0, $size[1] ?? 0]);
        self::assertSame('Indexed', $list[1]['color_space']);
        self::assertSame(4, getimagesize($list[1]['path'] ?? '')[0] ?? 0);
        if (function_exists('imagejpeg')) {
            self::assertSame('jpg', $list[2]['format'] ?? null);
            self::assertSame(144, $list[2]['dpi']);
            self::assertSame(IMAGETYPE_JPEG, getimagesize($list[2]['path'] ?? '')[2] ?? 0);
        }
        $paths = (new PdfDocument($pdf->path, engine: 'php'))->images($dir . '/again');
        self::assertCount(count($list), $paths);
        self::assertSame([], $pdf->imageInfo(null, 2, 5));
        array_map('unlink', [...glob($dir . '/again/*') ?: [], ...glob($dir . '/*.*') ?: []]);
        @rmdir($dir . '/again');
        @rmdir($dir);
    }

    public function testEngineSelection(): void
    {
        $bytes = self::onePage('BT /F1 12 Tf 72 700 Td (engine) Tj ET');
        self::assertSame('php', PdfDocument::fromString($bytes, 'php')->engine());
        $auto = PdfDocument::fromString($bytes);
        self::assertSame(self::hasPdftotext() ? 'poppler' : 'php', $auto->engine());
        self::assertSame('engine', trim($auto->text()));
        self::assertSame([], PdfDocument::fromString('%PDF-1.4 garbage', 'php')->pages());
        $this->expectException(\InvalidArgumentException::class);
        new PdfDocument('/nonexistent.pdf', engine: 'mupdf');
    }

    public function testNotAPdfIsReportedNotThrown(): void
    {
        $pdf = PdfDocument::fromString('<html>nope</html>', 'php');
        self::assertSame([], $pdf->pages());
        self::assertSame([], $pdf->links());
        self::assertStringContainsString('not a PDF', implode(' ', $pdf->warnings()));
    }

    public function testLexerPrimitives(): void
    {
        $lx = new Lexer("<< /A#20B (x\\)y) /H <48656C6C6F2> /N -1.5 /R 12 0 R /L [1 [2] true null] /K /RG >> 1 0 0 RG");
        $d = $lx->value();
        self::assertInstanceOf(Dict::class, $d);
        self::assertSame('x)y', $d->get('A B'));
        self::assertSame("Hello\x20", $d->get('H'));
        self::assertSame(-1.5, $d->get('N'));
        $r = $d->get('R');
        self::assertInstanceOf(Ref::class, $r);
        self::assertSame(12, $r->num);
        self::assertSame([1, [2], true, null], $d->get('L'));
        self::assertSame(Name::of('RG'), $d->get('K'));
        self::assertSame([1, 0, 0], [$lx->value(false), $lx->value(false), $lx->value(false)]);
        self::assertSame(Keyword::of('RG'), $lx->value(false));
    }

    public function testFilterPrimitives(): void
    {
        self::assertSame('Hello', Filters::ascii85('<~87cURDZ~>'));
        self::assertSame("\0\0\0\0x", Filters::ascii85(PdfWriter::ascii85("\0\0\0\0x")));
        self::assertSame('AB@', Filters::asciiHex('41 42 4>')); // odd digit padded with 0
        self::assertSame('aaab', Filters::runLength("\xFEa\x00b\x80", 100));
        // PNG Paeth/Sub/Avg rows, 2 columns
        $rows = "\x01\x01\x01" . "\x02\x01\x01" . "\x03\x02\x02" . "\x04\x01\x01";
        self::assertSame("\x01\x02\x02\x03\x03\x05\x04\x06", Filters::predict($rows, ['Predictor' => 15, 'Columns' => 2]));
        $this->expectException(\Pam\Crawl\Pdf\Parser\LimitExceeded::class);
        Filters::inflate((string) gzcompress(str_repeat('x', 100_000)), 1000);
    }

    public function testGlyphNamesAndCMapCodespaces(): void
    {
        self::assertSame('é', GlyphList::toUnicode('eacute'));
        self::assertSame('ﬁ', GlyphList::toUnicode('fi'));
        self::assertSame('ffi', GlyphList::toUnicode('f_f_i'));
        self::assertSame('A', GlyphList::toUnicode('A.sc'));
        self::assertSame('€', GlyphList::toUnicode('uni20AC'));
        self::assertSame('😀', GlyphList::toUnicode('u1F600'));
        self::assertSame('A', GlyphList::toUnicode('g41'));
        self::assertNull(GlyphList::toUnicode('.notdef'));
        $cmap = CMap::parse('2 begincodespacerange <00> <80> <8140> <FFFF> endcodespacerange 1 beginbfchar <8141> <4E00> endbfchar 1 begincidrange <8140> <817F> 100 endcidrange');
        self::assertSame([0x41, 0x8141, 0x42], $cmap->split("A\x81\x41B", 1));
        self::assertSame('一', $cmap->lookup(0x8141));
        self::assertSame(101, $cmap->cidOf(0x8141));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function realPdfs(): iterable
    {
        yield 'RFC 9309 (WeasyPrint, CID TrueType Identity-H)' => ['rfc9309.pdf', 'Robots Exclusion Protocol'];
        yield 'IRS Form W-9 (Type1C WinAnsi, two columns)' => ['fw9.pdf', 'Taxpayer Identification Number'];
        yield 'CTAN url.sty (pdfTeX Type1 custom encoding)' => ['url.pdf', 'Donald Arseneau'];
    }

    #[DataProvider('realPdfs')]
    public function testRealPdfsMatchPdftotext(string $file, string $phrase): void
    {
        $path = dirname(__DIR__, 2) . '/fixtures/pdf/' . $file;
        $php = new PdfDocument($path, engine: 'php');
        $text = $php->text();
        self::assertStringContainsString($phrase, $text);
        self::assertSame([], $php->warnings());
        if (!self::hasPdftotext()) {
            return;
        }
        $poppler = (string) shell_exec('pdftotext -enc UTF-8 ' . escapeshellarg($path) . ' - 2>/dev/null');
        self::assertGreaterThanOrEqual(0.9, self::jaccard($text, $poppler), $file);
        self::assertSame(count(explode("\f", rtrim($poppler, "\f"))), count($php->pages()));
    }

    public static function jaccard(string $a, string $b): float
    {
        preg_match_all('/\S+/u', mb_strtolower($a), $x);
        preg_match_all('/\S+/u', mb_strtolower($b), $y);
        $sa = array_count_values($x[0]);
        $sb = array_count_values($y[0]);
        $union = count($sa + $sb);
        return $union === 0 ? 1.0 : count(array_intersect_key($sa, $sb)) / $union;
    }

    private static function hasPdftotext(): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable($dir . '/pdftotext')) {
                return true;
            }
        }
        return false;
    }
}
