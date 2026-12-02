<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Content-stream interpreter for text (ISO 32000-1 §9): graphics/text state,
 * BT/ET, Tf, Tc/Tw/Tz/TL/Ts, Td/TD/Tm/T*, Tj/TJ/'/", Form XObjects (recursive, with their
 * own resources), inline images skipped. Produces positioned chunks for {@see Layout}.
 * Also records where image XObjects are painted (for effective DPI).
 */
final class TextExtractor
{
    private const array IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> text, x0, y0, x1, y1, size, word gap */
    private array $chunks = [];
    /** @var list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> */
    private array $vertical = [];
    /** @var array<int, array{0: float, 1: float}> image object => largest painted width/height in points */
    public array $placements = [];

    /** @var array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} */
    private array $ctm = self::IDENTITY;
    /** @var array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} */
    private array $tm = self::IDENTITY;
    /** @var array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} */
    private array $tlm = self::IDENTITY;
    private ?Font $font = null;
    private float $fs = 0.0;
    private float $tc = 0.0;
    private float $tw = 0.0;
    private float $th = 1.0;
    private float $tl = 0.0;
    private float $rise = 0.0;
    /** @var list<array{0: array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}, 1: ?Font, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float}> */
    private array $stack = [];
    /** @var list<int> */
    private array $forms = [];
    private int $rotate = 0;
    private int $ops = 0;

    public function __construct(private readonly Document $doc, private readonly bool $collectText = true)
    {
    }

    public function page(Page $page): string
    {
        $this->chunks = $this->vertical = $this->stack = $this->forms = [];
        $this->placements = [];
        $this->ctm = $this->tm = $this->tlm = self::IDENTITY;
        $this->font = null;
        $this->fs = $this->tc = $this->tw = $this->tl = $this->rise = 0.0;
        $this->th = 1.0;
        $this->rotate = $page->rotate;
        $this->run($this->doc->contents($page), $page->resources, 0);
        $text = $this->collectText ? Layout::text($this->chunks, $this->vertical) : '';
        $this->chunks = $this->vertical = [];
        return $text;
    }

    private function run(string $content, ?Dict $res, int $depth): void
    {
        $lx = new Lexer($content);
        $ops = [];
        while (true) {
            $lx->skipWs();
            if ($lx->pos >= $lx->len) {
                break;
            }
            $v = $lx->value(false);
            if (!$v instanceof Keyword) {
                $ops[] = $v;
                if (count($ops) > 1024) {
                    $ops = [];
                }
                continue;
            }
            if ((++$this->ops & 4095) === 0) {
                $this->doc->checkTime();
            }
            switch ($v->word) {
                case 'q':
                    if (count($this->stack) < 128) {
                        $this->stack[] = [$this->ctm, $this->font, $this->fs, $this->tc, $this->tw, $this->th, $this->tl, $this->rise];
                    }
                    break;
                case 'Q':
                    $this->restore();
                    break;
                case 'cm':
                    if (count($ops) >= 6) {
                        $this->ctm = self::mul(self::matrix($ops), $this->ctm);
                    }
                    break;
                case 'BT':
                    $this->tm = $this->tlm = self::IDENTITY;
                    break;
                case 'Tf':
                    if (count($ops) >= 2) {
                        $name = $ops[count($ops) - 2];
                        $this->fs = self::num($ops[count($ops) - 1]);
                        if ($name instanceof Name) {
                            $fonts = $this->doc->dictOf($res?->get('Font'));
                            $this->font = $fonts === null ? null : $this->doc->font($fonts->get($name->name));
                        }
                    }
                    break;
                case 'Tc':
                    $this->tc = self::num($ops[0] ?? 0);
                    break;
                case 'Tw':
                    $this->tw = self::num($ops[0] ?? 0);
                    break;
                case 'Tz':
                    $this->th = self::num($ops[0] ?? 100) / 100;
                    break;
                case 'TL':
                    $this->tl = self::num($ops[0] ?? 0);
                    break;
                case 'Ts':
                    $this->rise = self::num($ops[0] ?? 0);
                    break;
                case 'Td':
                    $this->moveText(self::num($ops[0] ?? 0), self::num($ops[1] ?? 0));
                    break;
                case 'TD':
                    $this->tl = -self::num($ops[1] ?? 0);
                    $this->moveText(self::num($ops[0] ?? 0), self::num($ops[1] ?? 0));
                    break;
                case 'Tm':
                    if (count($ops) >= 6) {
                        $this->tm = $this->tlm = self::matrix($ops);
                    }
                    break;
                case 'T*':
                    $this->moveText(0, -$this->tl);
                    break;
                case 'Tj':
                    if (is_string($ops[0] ?? null)) {
                        $this->show($ops[0]);
                    }
                    break;
                case "'":
                    $this->moveText(0, -$this->tl);
                    if (is_string($ops[0] ?? null)) {
                        $this->show($ops[0]);
                    }
                    break;
                case '"':
                    if (count($ops) >= 3 && is_string($ops[2])) {
                        $this->tw = self::num($ops[0]);
                        $this->tc = self::num($ops[1]);
                        $this->moveText(0, -$this->tl);
                        $this->show($ops[2]);
                    }
                    break;
                case 'TJ':
                    foreach (is_array($ops[0] ?? null) ? $ops[0] : [] as $item) {
                        if (is_string($item)) {
                            $this->show($item);
                        } elseif (is_int($item) || is_float($item)) {
                            $tx = -$item / 1000 * $this->fs * $this->th;
                            $this->tm[4] += $tx * $this->tm[0];
                            $this->tm[5] += $tx * $this->tm[1];
                        }
                    }
                    break;
                case 'Do':
                    if (($ops[0] ?? null) instanceof Name) {
                        $this->xobject($ops[0]->name, $res, $depth);
                    }
                    break;
                case 'BI':
                    $this->skipInlineImage($lx);
                    break;
            }
            $ops = [];
        }
    }

    private function restore(): void
    {
        $s = array_pop($this->stack);
        if ($s !== null) {
            [$this->ctm, $this->font, $this->fs, $this->tc, $this->tw, $this->th, $this->tl, $this->rise] = $s;
        }
    }

    private function xobject(string $name, ?Dict $res, int $depth): void
    {
        $xobjects = $this->doc->dictOf($res?->get('XObject'));
        $s = $xobjects === null ? null : $this->doc->streamOf($xobjects->get($name));
        if ($s === null) {
            return;
        }
        $subtype = $s->dict->name('Subtype');
        if ($subtype === 'Image') {
            $w = hypot($this->ctm[0], $this->ctm[1]);
            $h = hypot($this->ctm[2], $this->ctm[3]);
            $prev = $this->placements[$s->num] ?? [0.0, 0.0];
            $this->placements[$s->num] = [max($prev[0], $w), max($prev[1], $h)];
            return;
        }
        if ($subtype !== 'Form' || $depth >= 12 || in_array($s->num, $this->forms, true)) {
            return;
        }
        $saved = [$this->ctm, $this->font, $this->fs, $this->tc, $this->tw, $this->th, $this->tl, $this->rise];
        $tm = $this->tm;
        $tlm = $this->tlm;
        $depthStack = count($this->stack);
        $m = $this->doc->numbers($s->dict->get('Matrix'));
        if (count($m) >= 6) {
            $this->ctm = self::mul(self::matrix($m), $this->ctm);
        }
        $this->forms[] = $s->num;
        $this->run($this->doc->safeDecode($s), $this->doc->dictOf($s->dict->get('Resources')) ?? $res, $depth + 1);
        array_pop($this->forms);
        $this->stack = array_slice($this->stack, 0, $depthStack);
        [$this->ctm, $this->font, $this->fs, $this->tc, $this->tw, $this->th, $this->tl, $this->rise] = $saved;
        $this->tm = $tm;
        $this->tlm = $tlm;
    }

    private function skipInlineImage(Lexer $lx): void
    {
        $length = null;
        while (!$lx->atEnd()) {
            $v = $lx->value(false);
            if ($v instanceof Keyword && $v->word === 'ID') {
                break;
            }
            if ($v instanceof Name && ($v->name === 'L' || $v->name === 'Length')) {
                $n = $lx->value(false);
                $length = is_int($n) ? $n : null;
            }
        }
        $p = $lx->pos + 1;
        if ($length !== null && preg_match('/\G[\s\0]*EI(?![^\s\0])/', $lx->s, $m, 0, $p + $length)) {
            $lx->pos = $p + $length + strlen($m[0]);
            return;
        }
        if (preg_match('/[\s\0]EI(?=[\s\0]|$)/', $lx->s, $m, PREG_OFFSET_CAPTURE, $p)) {
            $lx->pos = $m[0][1] + 3;
        } else {
            $lx->pos = $lx->len;
        }
    }

    private function moveText(float $tx, float $ty): void
    {
        $this->tlm = [
            $this->tlm[0], $this->tlm[1], $this->tlm[2], $this->tlm[3],
            $tx * $this->tlm[0] + $ty * $this->tlm[2] + $this->tlm[4],
            $tx * $this->tlm[1] + $ty * $this->tlm[3] + $this->tlm[5],
        ];
        $this->tm = $this->tlm;
    }

    private function show(string $bytes): void
    {
        if ($this->font === null) {
            return;
        }
        if ($this->collectText && $this->tc * $this->th > 0.1 * abs($this->fs) && $this->fs != 0.0) {
            // wide character spacing (e.g. Ghostscript letter-spaced words): position every glyph
            foreach ($this->font->glyphs($bytes) as [$t, $gw, $isSpace]) {
                $this->showRun($t, $gw * $this->fs * $this->th, ($gw * $this->fs + $this->tc + ($isSpace ? $this->tw : 0.0)) * $this->th);
            }
            return;
        }
        [$text, $w, $n, $spaces] = $this->font->decode($bytes);
        $advance = ($w * $this->fs + $this->tc * $n + $this->tw * $spaces) * $this->th;
        $this->showRun($text, $advance - ($n > 0 ? $this->tc * $this->th : 0.0), $advance);
    }

    /** Emit $text (visible extent $width) at the current text position, then advance by $tx (text space). */
    private function showRun(string $text, float $width, float $tx): void
    {
        if ($this->font !== null && $this->collectText && $text !== '') {
            $m = self::mul($this->tm, $this->ctm);
            $x0 = $this->rise * $m[2] + $m[4];
            $y0 = $this->rise * $m[3] + $m[5];
            $x1 = $width * $m[0] + $x0;
            $y1 = $width * $m[1] + $y0;
            $size = abs($this->fs) * $this->font->sizeScale * hypot($m[2], $m[3]);
            $this->emit($text, $x0, $y0, $x1, $y1, $size, $this->font->reliableWidths ? 0.11 : 0.2);
        }
        $this->tm[4] += $tx * $this->tm[0];
        $this->tm[5] += $tx * $this->tm[1];
    }

    private function emit(string $text, float $x0, float $y0, float $x1, float $y1, float $size, float $gapFactor): void
    {
        if (!$this->collectText) {
            return;
        }
        if ($this->rotate !== 0) {
            [$x0, $y0] = $this->rotatePoint($x0, $y0);
            [$x1, $y1] = $this->rotatePoint($x1, $y1);
        }
        $size = max($size, 0.5);
        $thr = $gapFactor * $size;
        $dx = $x1 - $x0;
        $dy = $y1 - $y0;
        if (abs($dy) > 0.01 * $size && abs($dy) > abs($dx) * 0.3) {
            $this->vertical[] = [$text, $x0, $y0, $x1, $y1, $size, $thr];
            return;
        }
        $last = array_key_last($this->chunks);
        if ($last !== null) {
            $p = $this->chunks[$last];
            if (abs($y0 - $p[4]) < 0.2 * $size && abs($size - $p[5]) < 0.3 * $size) {
                $gap = $x0 - $p[3];
                if ($gap > -0.3 * $size && $gap <= $thr) {
                    $sep = $gap > $thr && !str_ends_with($p[0], ' ') && !str_starts_with($text, ' ') ? ' ' : '';
                    $this->chunks[$last][0] = $p[0] . $sep . $text;
                    $this->chunks[$last][3] = $x1;
                    $this->chunks[$last][4] = $y1;
                    return;
                }
            }
        }
        if (count($this->chunks) < 500_000) {
            $this->chunks[] = [$text, $x0, $y0, $x1, $y1, $size, $thr];
        }
    }

    /** @return array{0: float, 1: float} */
    private function rotatePoint(float $x, float $y): array
    {
        return match ($this->rotate) {
            90 => [$y, -$x],
            180 => [-$x, -$y],
            270 => [-$y, $x],
            default => [$x, $y],
        };
    }

    private static function num(mixed $v): float
    {
        return is_int($v) || is_float($v) ? (float) $v : 0.0;
    }

    /**
     * @param list<mixed> $ops
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private static function matrix(array $ops): array
    {
        $o = array_slice($ops, -6);
        return [self::num($o[0] ?? 1), self::num($o[1] ?? 0), self::num($o[2] ?? 0), self::num($o[3] ?? 1), self::num($o[4] ?? 0), self::num($o[5] ?? 0)];
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $a
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $b
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private static function mul(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }
}
