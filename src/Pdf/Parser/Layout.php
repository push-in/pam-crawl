<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Reading order for one page: drop duplicated (fake-bold) runs, group chunks into
 * lines by baseline (top to bottom), order each line left to right inserting word spaces
 * from horizontal gaps, and mark paragraph breaks from large vertical gaps.
 */
final class Layout
{
    /**
     * @param list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $chunks text, x0, y0, x1, y1, size, word gap
     * @param list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $vertical rotated runs, in stream order
     */
    public static function text(array $chunks, array $vertical = []): string
    {
        $seen = [];
        $kept = [];
        foreach ($chunks as $c) {
            if (trim($c[0]) === '') {
                continue;
            }
            $q = max(0.5, $c[5] * 0.3);
            $key = $c[0] . "\0" . (int) round($c[1] / $q) . "\0" . (int) round($c[2] / $q);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $kept[] = $c;
        }
        $out = '';
        foreach (self::cut($kept, 0) as $block) {
            $text = self::lines($block);
            if ($text !== '') {
                $out .= ($out === '' ? '' : "\n\n") . $text;
            }
        }

        // rotated / vertical runs: join in stream order, word gaps by distance
        $vtext = '';
        $prev = null;
        foreach ($vertical as $c) {
            if ($prev !== null) {
                $dist = hypot($c[1] - $prev[3], $c[2] - $prev[4]);
                if ($dist > 2.5 * $c[5]) {
                    $vtext .= "\n";
                } elseif ($dist > $c[6] && !str_ends_with($vtext, ' ') && !str_starts_with($c[0], ' ')) {
                    $vtext .= ' ';
                }
            }
            $vtext .= $c[0];
            $prev = $c;
        }
        $vtext = trim($vtext);
        if ($vtext !== '') {
            $out .= ($out === '' ? '' : "\n\n") . $vtext;
        }
        return trim($out, "\n");
    }

    /** @param list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $chunks */
    private static function lines(array $chunks): string
    {
        usort($chunks, static fn (array $a, array $b): int => $b[2] <=> $a[2] ?: $a[1] <=> $b[1]);

        $lines = [];
        $line = [];
        $lineY = 0.0;
        $lineSize = 0.0;
        foreach ($chunks as $c) {
            // same baseline; super/subscripts in a smaller size attach to the line next to them
            $big = max($lineSize, $c[5]);
            $tol = abs($lineSize - $c[5]) > 0.15 * $big ? 0.6 * $big : 0.5 * min($lineSize, $c[5]);
            if ($line !== [] && abs($lineY - $c[2]) <= $tol) {
                $line[] = $c;
                $lineSize = max($lineSize, $c[5]);
                continue;
            }
            if ($line !== []) {
                $lines[] = [$lineY, $lineSize, $line];
            }
            $line = [$c];
            $lineY = $c[2];
            $lineSize = $c[5];
        }
        if ($line !== []) {
            $lines[] = [$lineY, $lineSize, $line];
        }

        $out = '';
        $prevY = null;
        $prevSize = 0.0;
        foreach ($lines as [$y, $size, $items]) {
            usort($items, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $text = '';
            $end = null;
            foreach ($items as $c) {
                if ($end !== null) {
                    $gap = $c[1] - $end;
                    if ($gap > $c[6] && !str_ends_with($text, ' ') && !str_starts_with($c[0], ' ')) {
                        $text .= ' ';
                    }
                }
                $text .= $c[0];
                $end = $end === null ? $c[3] : max($end, $c[3]);
            }
            $text = rtrim(preg_replace('/ {2,}/', ' ', $text) ?? $text);
            if ($prevY !== null) {
                $para = ($prevY - $y) > 1.9 * max($prevSize, $size);
                if (!$para && preg_match('/\p{Ll}-$/u', $out) && preg_match('/^\p{Ll}/u', $text)) {
                    $out = substr($out, 0, -1); // de-hyphenate words split across lines
                } else {
                    $out .= $para ? "\n\n" : "\n";
                }
            }
            $out .= $text;
            $prevY = $y;
            $prevSize = $size;
        }

        return $out;
    }

    /**
     * Recursive XY-cut: split at the widest whitespace gap (vertical gutter between columns or
     * horizontal gap between paragraphs) until no significant gap remains.
     * @param list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $chunks
     * @return list<list<array{0: string, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}>>
     */
    private static function cut(array $chunks, int $depth): array
    {
        $n = count($chunks);
        if ($n < 2 || $depth > 24) {
            return [$chunks];
        }
        $sizes = array_column($chunks, 5);
        sort($sizes);
        $med = max(1.0, $sizes[intdiv($n, 2)]);

        // horizontal gaps (between bands of lines)
        $order = range(0, $n - 1);
        usort($order, static fn (int $a, int $b): int => ($chunks[$b][2] + 0.85 * $chunks[$b][5]) <=> ($chunks[$a][2] + 0.85 * $chunks[$a][5]));
        $hGroups = [];
        $cur = [];
        $low = null;
        $hBest = 0.0;
        foreach ($order as $i) {
            $c = $chunks[$i];
            $top = $c[2] + 0.85 * $c[5];
            if ($low !== null && $low - $top >= 0.9 * $med) {
                $hBest = max($hBest, $low - $top);
                $hGroups[] = $cur;
                $cur = [];
                $low = null;
            }
            $cur[] = $c;
            $bottom = $c[2] - 0.25 * $c[5];
            $low = $low === null ? $bottom : min($low, $bottom);
        }
        $hGroups[] = $cur;

        // vertical gutters (between columns); each side must hold at least two lines
        usort($chunks, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $vGroups = [];
        $cur = [];
        $right = null;
        $vBest = 0.0;
        foreach ($chunks as $c) {
            if ($right !== null && $c[1] - $right >= max(1.5 * $med, 6.0)) {
                $vBest = max($vBest, $c[1] - $right);
                $vGroups[] = $cur;
                $cur = [];
            }
            $cur[] = $c;
            $right = $right === null ? max($c[1], $c[3]) : max($right, $c[1], $c[3]);
        }
        $vGroups[] = $cur;
        if (count($vGroups) > 1) {
            foreach ($vGroups as $g) {
                $baselines = [];
                foreach ($g as $c) {
                    $baselines[(int) round($c[2] / (0.5 * $med))] = true;
                }
                if (count($baselines) < 2) {
                    $vGroups = [];
                    break;
                }
            }
        }

        $groups = count($vGroups) > 1 && ($vBest >= $hBest || count($hGroups) < 2) ? $vGroups
            : (count($hGroups) > 1 ? $hGroups : []);
        if ($groups === []) {
            return [$chunks];
        }
        $out = [];
        foreach ($groups as $g) {
            foreach (self::cut($g, $depth + 1) as $block) {
                $out[] = $block;
            }
        }
        return $out;
    }
}
