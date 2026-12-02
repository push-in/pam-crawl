<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Character code → Unicode + advance width for one PDF font.
 * Simple fonts (Type1/TrueType/Type3): base encoding + /Differences (Adobe glyph names),
 * built-in Type1 encodings, standard-14 metrics. Composite (Type0) fonts: Identity-H/V,
 * embedded encoding CMaps, UCS-2 CMaps, /W widths. /ToUnicode always wins.
 */
final class Font
{
    private const array LIGATURES = ["\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi', "\u{FB04}" => 'ffl', "\u{FB05}" => 'st', "\u{FB06}" => 'st', "\u{00AD}" => '', "\u{FEFF}" => ''];

    /** Helvetica and Times-Roman AFM widths for codes 32..126. */
    private const array HELVETICA = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const array TIMES = [250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278, 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444, 921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722, 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500, 333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500, 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541];

    public string $name = '';
    public string $subtype = '';
    private bool $composite = false;
    private ?CMap $toUnicode = null;
    private ?CMap $encoding = null;
    private bool $ucs2 = false;
    /** @var array<int, string> simple fonts: code => Unicode */
    private array $codeMap = [];
    /** @var array<int, float> code (simple) or CID (composite) => width in glyph units */
    private array $widths = [];
    private float $defaultWidth = 0.0;
    private float $scale = 0.001;
    public float $sizeScale = 1.0;
    public bool $reliableWidths = true;
    /** @var array<int, array{0: string, 1: float}> */
    private array $glyphs = [];

    public static function fromDict(Document $doc, Dict $d): self
    {
        $f = new self();
        $f->subtype = $doc->nameOf($d->get('Subtype')) ?? 'Type1';
        $base = $doc->nameOf($d->get('BaseFont')) ?? '';
        $f->name = (string) preg_replace('/^[A-Z]{6}\+/', '', $base);
        $tu = $doc->streamOf($d->get('ToUnicode'));
        if ($tu !== null) {
            $f->toUnicode = CMap::parse($doc->safeDecode($tu));
        }
        if ($f->subtype === 'Type0') {
            $f->initComposite($doc, $d);
        } else {
            $f->initSimple($doc, $d);
        }
        return $f;
    }

    private function initComposite(Document $doc, Dict $d): void
    {
        $this->composite = true;
        $enc = $doc->resolve($d->get('Encoding'));
        if ($enc instanceof Name) {
            $this->ucs2 = (bool) preg_match('/UCS2|UTF16/', $enc->name);
            if (!str_starts_with($enc->name, 'Identity') && !$this->ucs2) {
                $doc->warn('predefined CMap ' . $enc->name . ' approximated as 2-byte identity');
            }
        } elseif ($enc instanceof Stream) {
            $this->encoding = CMap::parse($doc->safeDecode($enc));
            $use = $this->encoding->useCMap;
            if ($use !== null && preg_match('/UCS2|UTF16/', $use) && !$this->encoding->hasCids()) {
                $this->ucs2 = true;
            }
            $parent = $doc->streamOf($doc->dictOf($enc)?->get('UseCMap'));
            if ($parent !== null) {
                $this->encoding->merge(CMap::parse($doc->safeDecode($parent)));
            }
        }
        $desc = $doc->dictOf($doc->listOf($d->get('DescendantFonts'))[0] ?? null);
        if ($desc === null) {
            $this->defaultWidth = 1000;
            return;
        }
        $this->defaultWidth = $doc->numOf($desc->get('DW'), 1000.0);
        $w = $doc->listOf($desc->get('W'));
        $n = count($w);
        $total = 0;
        for ($i = 0; $i < $n && $total < 200_000;) {
            $first = $doc->intOf($w[$i]);
            $next = $doc->resolve($w[$i + 1] ?? null);
            if (is_array($next)) {
                foreach (array_values($next) as $k => $width) {
                    $this->widths[$first + $k] = $doc->numOf($width);
                    $total++;
                }
                $i += 2;
            } else {
                $last = $doc->intOf($next);
                $width = $doc->numOf($w[$i + 2] ?? null);
                for ($c = $first; $c <= $last && $total < 200_000; $c++, $total++) {
                    $this->widths[$c] = $width;
                }
                $i += 3;
            }
        }
    }

    private function initSimple(Document $doc, Dict $d): void
    {
        $descriptor = $doc->dictOf($d->get('FontDescriptor'));
        $flags = $descriptor === null ? 0 : $doc->intOf($descriptor->get('Flags'));
        $symbolic = ($flags & 4) !== 0 && ($flags & 32) === 0;
        $enc = $doc->resolve($d->get('Encoding'));
        $table = null;
        $diffs = [];
        if ($enc instanceof Name) {
            $table = Encodings::named($enc->name);
        } elseif ($enc instanceof Dict) {
            $bn = $doc->nameOf($enc->get('BaseEncoding'));
            $table = $bn !== null ? Encodings::named($bn) : null;
            $diffs = $doc->listOf($enc->get('Differences'));
        }
        $lname = strtolower($this->name);
        $builtin = [];
        if ($table === null) {
            if (str_contains($lname, 'symbol')) {
                $table = Encodings::SYMBOL;
            } elseif (str_contains($lname, 'dingbats')) {
                $table = array_fill(0, 256, '');
            } elseif ($descriptor !== null && ($ff = $doc->streamOf($descriptor->get('FontFile'))) !== null) {
                $builtin = self::type1Encoding($doc->safeDecode($ff));
                $table = $builtin === [] || isset($builtin[-1]) ? Encodings::STANDARD : array_fill(0, 256, '');
                unset($builtin[-1]);
            } elseif ($this->subtype === 'TrueType' || $symbolic) {
                $table = Encodings::WIN_ANSI;
            } else {
                $table = Encodings::STANDARD;
            }
        }
        foreach ($table as $code => $u) {
            $this->codeMap[$code] = $u;
        }
        foreach ($builtin as $code => $glyph) {
            $this->codeMap[$code] = GlyphList::toUnicode($glyph) ?? '';
        }
        $code = 0;
        foreach ($diffs as $item) {
            $item = $doc->resolve($item);
            if (is_int($item) || is_float($item)) {
                $code = (int) $item;
            } elseif ($item instanceof Name) {
                if ($code >= 0 && $code < 256) {
                    $u = GlyphList::toUnicode($item->name);
                    $this->codeMap[$code] = $u ?? ($code >= 32 && $code < 127 ? chr($code) : '');
                }
                $code++;
            }
        }
        if ($this->subtype === 'Type3') {
            $m = $doc->numbers($d->get('FontMatrix'));
            if (count($m) >= 4 && $m[0] != 0.0) {
                $this->scale = abs($m[0]);
                $this->sizeScale = abs($m[3]) > 0 ? abs($m[3]) / 0.001 : 1.0;
                if ($this->sizeScale > 50 || $this->sizeScale < 0.02) {
                    $this->sizeScale = 1.0;
                }
            }
        }
        $first = $doc->intOf($d->get('FirstChar'));
        $widths = $doc->listOf($d->get('Widths'));
        $this->defaultWidth = $descriptor === null ? 0.0 : $doc->numOf($descriptor->get('MissingWidth'));
        if ($widths !== []) {
            foreach ($widths as $i => $w) {
                $this->widths[$first + $i] = $doc->numOf($w);
            }
            return;
        }
        // standard 14 (or unembedded font without /Widths): built-in metrics
        $this->reliableWidths = false;
        $metrics = str_contains($lname, 'courier') || str_contains($lname, 'mono') ? null
            : (str_contains($lname, 'times') || str_contains($lname, 'serif') && !str_contains($lname, 'sans') ? self::TIMES : self::HELVETICA);
        for ($c = 0; $c < 256; $c++) {
            $u = $this->codeMap[$c] ?? '';
            $o = $u === '' ? 0 : (mb_ord($u, 'UTF-8') ?: 0);
            $this->widths[$c] = $metrics === null ? 600.0 : (float) ($o >= 32 && $o <= 126 ? $metrics[$o - 32] : ($u === '' ? 0 : 556));
        }
    }

    /**
     * Built-in encoding of an embedded Type 1 font program (cleartext part).
     * @return array<int, string> code => glyph name; key -1 set when it is StandardEncoding
     */
    private static function type1Encoding(string $program): array
    {
        $head = substr($program, 0, (int) (strpos($program, 'eexec') ?: min(strlen($program), 65536)));
        if (preg_match('#/Encoding\s+StandardEncoding\s+def#', $head)) {
            return [-1 => ''];
        }
        $out = [];
        if (preg_match_all('#dup\s+(\d+)\s*/([^\s/\[\]{}()<>]+)\s+put#', $head, $m, PREG_SET_ORDER)) {
            foreach ($m as $e) {
                $code = (int) $e[1];
                if ($code < 256) {
                    $out[$code] = $e[2];
                }
            }
        }
        return $out;
    }

    /**
     * Decode a shown string.
     * @return array{0: string, 1: float, 2: int, 3: int} text, sum of widths (text space, per unit size), glyph count, single-byte spaces
     */
    public function decode(string $bytes): array
    {
        $text = '';
        $w = 0.0;
        if (!$this->composite) {
            $n = strlen($bytes);
            $spaces = 0;
            for ($i = 0; $i < $n; $i++) {
                $c = ord($bytes[$i]);
                $g = $this->glyphs[$c] ??= $this->glyph($c);
                $text .= $g[0];
                $w += $g[1];
                if ($c === 32) {
                    $spaces++;
                }
            }
            return [$text, $w, $n, $spaces];
        }
        // embedded encoding CMap: its codespace; Identity-H/V and predefined CMaps: 2-byte codes
        $codes = $this->encoding !== null && $this->encoding->codespace !== []
            ? $this->encoding->split($bytes, 2)
            : array_values(unpack('n*', strlen($bytes) % 2 === 1 ? $bytes . "\0" : $bytes) ?: []);
        foreach ($codes as $c) {
            if (count($this->glyphs) > 70_000) {
                $this->glyphs = [];
            }
            $g = $this->glyphs[$c] ??= $this->glyph($c);
            $text .= $g[0];
            $w += $g[1];
        }
        return [$text, $w, count($codes), 0];
    }

    /**
     * Per-glyph decoding (used when character spacing is wide enough to separate words).
     * @return list<array{0: string, 1: float, 2: bool}> text, width, is single-byte space
     */
    public function glyphs(string $bytes): array
    {
        $codes = $this->composite
            ? ($this->encoding !== null && $this->encoding->codespace !== [] ? $this->encoding->split($bytes, 2) : array_values(unpack('n*', strlen($bytes) % 2 === 1 ? $bytes . "\0" : $bytes) ?: []))
            : array_values(unpack('C*', $bytes) ?: []);
        $out = [];
        foreach ($codes as $c) {
            $g = $this->glyphs[$c] ??= $this->glyph($c);
            $out[] = [$g[0], $g[1], !$this->composite && $c === 32];
        }
        return $out;
    }

    /** @return array{0: string, 1: float} */
    private function glyph(int $code): array
    {
        $u = $this->toUnicode?->lookup($code);
        if ($u === null || $u === '') {
            if ($this->composite) {
                $u = $this->ucs2 && ($code < 0xD800 || $code > 0xDFFF) ? (mb_chr($code, 'UTF-8') ?: '') : '';
            } else {
                $u = $this->codeMap[$code] ?? '';
            }
        }
        if ($u !== '' && (strlen($u) > 1 || ord($u) < 32)) {
            $u = strtr($u, self::LIGATURES);
            $u = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $u) ?? $u;
            if ($u === "\t" || $u === "\r" || $u === "\n") {
                $u = ' ';
            }
        }
        if ($this->composite) {
            $cid = $this->encoding?->cidOf($code) ?? $code;
            $w = $this->widths[$cid] ?? $this->defaultWidth;
        } else {
            $w = $this->widths[$code] ?? $this->defaultWidth;
        }
        return [$u, $w * $this->scale];
    }

    /** Width of a space in text space units per unit font size (fallback 0.25 em). */
    public function spaceWidth(): float
    {
        if ($this->composite) {
            return 0.25;
        }
        $g = $this->glyphs[32] ??= $this->glyph(32);
        return $g[1] > 0 ? $g[1] : 0.25;
    }
}
