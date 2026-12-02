<?php

declare(strict_types=1);

namespace Pam\Crawl\Text;

/**
 * Agglomerative hierarchical clustering, a port of SciPy's `linkage` (nearest-neighbour
 * chain, Lance-Williams updates) and `fcluster(criterion="distance")`, so labels match
 * `scipy.cluster.hierarchy` for the same distances.
 *
 *   $labels = Hierarchical::cluster($vectors, maxDist: 0.2, method: 'ward'); // [1, 1, 2, ...]
 *
 * Methods: ward, average, complete, single, weighted. O(n²) time and memory
 * (the condensed distance matrix holds n(n-1)/2 floats).
 */
final class Hierarchical
{
    public const array METHODS = ['ward', 'average', 'complete', 'single', 'weighted'];

    /**
     * Flat cluster labels (1-based) for vectors under cosine distance.
     *
     * @param list<list<float>> $vectors
     * @return list<int>
     */
    public static function cluster(array $vectors, float $maxDist, string $method = 'ward'): array
    {
        $n = count($vectors);
        if ($n < 2) {
            return $n === 1 ? [1] : [];
        }
        return self::fcluster(self::linkage(self::cosineDistances($vectors), $n, $method), $maxDist, $n);
    }

    /**
     * SciPy `pdist(X, "cosine")`: condensed upper-triangle distances, row by row.
     *
     * @param list<list<float>> $vectors
     * @return list<float>
     */
    public static function cosineDistances(array $vectors): array
    {
        $unit = [];
        foreach ($vectors as $v) {
            $sum = 0.0;
            foreach ($v as $x) {
                $sum += $x * $x;
            }
            $norm = sqrt($sum);
            $unit[] = $norm > 0.0 ? array_map(static fn (float $x): float => $x / $norm, $v) : $v;
        }
        $n = count($unit);
        $out = [];
        for ($i = 0; $i < $n; ++$i) {
            $a = $unit[$i];
            for ($j = $i + 1; $j < $n; ++$j) {
                $b = $unit[$j];
                $dot = 0.0;
                foreach ($a as $k => $x) {
                    $dot += $x * $b[$k];
                }
                $out[] = min(2.0, max(0.0, 1.0 - $dot));
            }
        }
        return $out;
    }

    /**
     * SciPy linkage matrix rows [left, right, distance, size], sorted by distance,
     * with cluster ids n.. for merged nodes (left < right).
     *
     * @param list<float> $condensed n(n-1)/2 pairwise distances
     * @return list<array{int, int, float, int}>
     */
    public static function linkage(array $condensed, int $n, string $method = 'ward'): array
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException("Unknown linkage method \"$method\" (use " . implode(', ', self::METHODS) . ')');
        }
        if ($n < 2 || count($condensed) !== intdiv($n * ($n - 1), 2)) {
            throw new \InvalidArgumentException('Condensed distance matrix must hold n(n-1)/2 values for n >= 2');
        }
        $d = $condensed;
        $size = array_fill(0, $n, 1);
        $z = [];
        $chain = [];
        for ($k = 0; $k < $n - 1; ++$k) {
            [$x, $y, $min] = self::mutualNeighbours($d, $size, $chain, $n);
            if ($x > $y) {
                [$x, $y] = [$y, $x];
            }
            $nx = $size[$x];
            $ny = $size[$y];
            $z[] = [$x, $y, $min, $nx + $ny];
            $size[$x] = 0;
            $size[$y] = $nx + $ny;
            for ($i = 0; $i < $n; ++$i) {
                $ni = $size[$i];
                if ($ni === 0 || $i === $y) {
                    continue;
                }
                $dxi = $d[self::index($n, $i, $x)];
                $dyi = $d[self::index($n, $i, $y)];
                $d[self::index($n, $i, $y)] = match ($method) {
                    'ward' => sqrt(max(0.0, (($ni + $nx) * $dxi * $dxi + ($ni + $ny) * $dyi * $dyi - $ni * $min * $min) / ($nx + $ny + $ni))),
                    'average' => ($nx * $dxi + $ny * $dyi) / ($nx + $ny),
                    'complete' => max($dxi, $dyi),
                    'single' => min($dxi, $dyi),
                    default => 0.5 * ($dxi + $dyi),
                };
            }
        }
        // stable sort by distance (numpy mergesort), then relabel with union-find (scipy `label`)
        $order = array_keys($z);
        usort($order, static fn (int $a, int $b): int => [$z[$a][2], $a] <=> [$z[$b][2], $b]);
        $parent = range(0, 2 * $n - 2);
        $sizes = array_fill(0, 2 * $n - 1, 1);
        $next = $n;
        $find = static function (int $x) use (&$parent): int {
            $root = $x;
            while ($parent[$root] !== $root) {
                $root = $parent[$root];
            }
            while ($parent[$x] !== $root) {
                [$x, $parent[$x]] = [$parent[$x], $root];
            }
            return $root;
        };
        $out = [];
        foreach ($order as $row) {
            [$a, $b, $dist] = $z[$row];
            $ra = $find($a);
            $rb = $find($b);
            $parent[$ra] = $next;
            $parent[$rb] = $next;
            $sizes[$next] = $sizes[$ra] + $sizes[$rb];
            $out[] = [min($ra, $rb), max($ra, $rb), $dist, $sizes[$next]];
            ++$next;
        }
        return $out;
    }

    /**
     * Follows the nearest-neighbour chain until two clusters are each other's nearest
     * (SciPy nn_chain: ties prefer the previous chain element), and pops them.
     *
     * @param array<int, float> $d condensed distances
     * @param array<int, int> $size cluster sizes (0 = merged away)
     * @param list<int> $chain
     * @return array{int, int, float}
     */
    private static function mutualNeighbours(array $d, array $size, array &$chain, int $n): array
    {
        if ($chain === []) {
            foreach ($size as $i => $s) {
                if ($s > 0) {
                    $chain[] = $i;
                    break;
                }
            }
        }
        while (true) {
            $len = count($chain);
            $x = $chain[$len - 1];
            $prev = $len > 1 ? $chain[$len - 2] : -1;
            $y = $prev;
            $min = $prev >= 0 ? $d[self::index($n, $x, $prev)] : INF;
            for ($i = 0; $i < $n; ++$i) {
                if ($size[$i] === 0 || $i === $x) {
                    continue;
                }
                $dist = $d[self::index($n, $x, $i)];
                if ($dist < $min) {
                    $min = $dist;
                    $y = $i;
                }
            }
            if ($prev >= 0 && $y === $prev) {
                array_splice($chain, -2);
                return [$x, $y, $min];
            }
            $chain[] = $y;
        }
    }

    /** Position of pair (i, j), i != j, in a condensed matrix. */
    private static function index(int $n, int $i, int $j): int
    {
        if ($i > $j) {
            [$i, $j] = [$j, $i];
        }
        return $n * $i - intdiv($i * ($i + 1), 2) + $j - $i - 1;
    }

    /**
     * SciPy `fcluster(Z, t, criterion="distance")`: observations in one flat cluster have
     * cophenetic distance <= t. Labels are numbered in the same tree order as SciPy.
     *
     * @param list<array{int, int, float, int}> $z
     * @return list<int> label per observation (1-based)
     */
    public static function fcluster(array $z, float $t, int $n): array
    {
        if ($n === 1) {
            return [1];
        }
        $maxDist = [];
        foreach ($z as $i => [$l, $r, $dist]) {
            $m = $dist;
            if ($l >= $n) {
                $m = max($m, $maxDist[$l - $n]);
            }
            if ($r >= $n) {
                $m = max($m, $maxDist[$r - $n]);
            }
            $maxDist[$i] = $m;
        }
        $labels = array_fill(0, $n, 0);
        $visited = array_fill(0, $n - 1, false);
        $stack = [2 * $n - 2];
        $k = 0;
        $ms = -1;
        $nc = 0;
        while ($k >= 0) {
            $root = $stack[$k] - $n;
            [$l, $r] = $z[$root];
            if ($ms === -1 && $maxDist[$root] <= $t) {
                $ms = $k;
                ++$nc;
            }
            if ($l >= $n && !$visited[$l - $n]) {
                $visited[$l - $n] = true;
                $stack[++$k] = $l;
                continue;
            }
            if ($r >= $n && !$visited[$r - $n]) {
                $visited[$r - $n] = true;
                $stack[++$k] = $r;
                continue;
            }
            foreach ([$l, $r] as $leaf) {
                if ($leaf < $n) {
                    if ($ms === -1) {
                        ++$nc;
                    }
                    $labels[$leaf] = $nc;
                }
            }
            if ($ms === $k) {
                $ms = -1;
            }
            --$k;
        }
        return array_values($labels);
    }
}
