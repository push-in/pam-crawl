<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal CMap programs: ToUnicode (bfchar / bfrange incl. array form) and embedded
 * encoding CMaps (cidchar / cidrange), with codespace ranges for multi-byte codes.
 */
final class CMap
{
    /** @var array<int, list<array{0: int, 1: int}>> byte length => [lo, hi] */
    public array $codespace = [];
    /** @var array<int, string> code => UTF-8 */
    public array $unicode = [];
    /** @var list<array{0: int, 1: int, 2: string}> large bfranges kept unexpanded: lo, hi, UTF-16BE start */
    private array $uniRanges = [];
    /** @var array<int, int> code => CID */
    public array $cid = [];
    /** @var list<array{0: int, 1: int, 2: int}> lo, hi, first CID */
    private array $cidRanges = [];
    public ?string $useCMap = null;
    public bool $vertical = false;

    public static function parse(string $data): self
    {
        $map = new self();
        $lx = new Lexer($data);
        $ops = [];
        $guard = 0;
        while (!$lx->atEnd() && $guard++ < 2_000_000) {
            $v = $lx->value(false);
            if (!$v instanceof Keyword) {
                $ops[] = $v;
                continue;
            }
            switch ($v->word) {
                case 'endcodespacerange':
                    for ($i = 0; $i + 1 < count($ops); $i += 2) {
                        if (is_string($ops[$i]) && is_string($ops[$i + 1]) && $ops[$i] !== '') {
                            $map->codespace[strlen($ops[$i])][] = [self::int($ops[$i]), self::int($ops[$i + 1])];
                        }
                    }
                    break;
                case 'endbfchar':
                    for ($i = 0; $i + 1 < count($ops); $i += 2) {
                        if (is_string($ops[$i])) {
                            $dst = $ops[$i + 1];
                            $map->unicode[self::int($ops[$i])] = $dst instanceof Name ? (GlyphList::toUnicode($dst->name) ?? '') : self::utf16(is_string($dst) ? $dst : '');
                        }
                    }
                    break;
                case 'endbfrange':
                    for ($i = 0; $i + 2 < count($ops); $i += 3) {
                        [$lo, $hi, $dst] = [$ops[$i], $ops[$i + 1], $ops[$i + 2]];
                        if (!is_string($lo) || !is_string($hi)) {
                            continue;
                        }
                        $lo = self::int($lo);
                        $hi = self::int($hi);
                        if ($hi < $lo) {
                            continue;
                        }
                        if (is_array($dst)) {
                            foreach (array_values($dst) as $k => $d) {
                                if ($lo + $k > $hi) {
                                    break;
                                }
                                $map->unicode[$lo + $k] = self::utf16(is_string($d) ? $d : '');
                            }
                        } elseif (is_string($dst)) {
                            if ($hi - $lo > 4096) {
                                $map->uniRanges[] = [$lo, $hi, $dst];
                            } else {
                                for ($c = $lo; $c <= $hi; $c++) {
                                    $map->unicode[$c] = self::utf16(self::increment($dst, $c - $lo));
                                }
                            }
                        }
                    }
                    break;
                case 'endcidchar':
                    for ($i = 0; $i + 1 < count($ops); $i += 2) {
                        if (is_string($ops[$i]) && is_int($ops[$i + 1])) {
                            $map->cid[self::int($ops[$i])] = $ops[$i + 1];
                        }
                    }
                    break;
                case 'endcidrange':
                    for ($i = 0; $i + 2 < count($ops); $i += 3) {
                        if (is_string($ops[$i]) && is_string($ops[$i + 1]) && is_int($ops[$i + 2])) {
                            $map->cidRanges[] = [self::int($ops[$i]), self::int($ops[$i + 1]), $ops[$i + 2]];
                        }
                    }
                    break;
                case 'usecmap':
                    $last = end($ops);
                    if ($last instanceof Name) {
                        $map->useCMap = $last->name;
                    }
                    break;
                case 'def':
                    if (count($ops) >= 2 && $ops[count($ops) - 2] instanceof Name && $ops[count($ops) - 2]->name === 'WMode' && $ops[count($ops) - 1] === 1) {
                        $map->vertical = true;
                    }
                    break;
            }
            $ops = [];
        }
        return $map;
    }

    public function lookup(int $code): ?string
    {
        if (isset($this->unicode[$code])) {
            return $this->unicode[$code];
        }
        foreach ($this->uniRanges as [$lo, $hi, $dst]) {
            if ($code >= $lo && $code <= $hi) {
                return self::utf16(self::increment($dst, $code - $lo));
            }
        }
        return null;
    }

    public function cidOf(int $code): ?int
    {
        if (isset($this->cid[$code])) {
            return $this->cid[$code];
        }
        foreach ($this->cidRanges as [$lo, $hi, $first]) {
            if ($code >= $lo && $code <= $hi) {
                return $first + $code - $lo;
            }
        }
        return null;
    }

    public function hasCids(): bool
    {
        return $this->cid !== [] || $this->cidRanges !== [];
    }

    public function merge(self $parent): void
    {
        $this->unicode += $parent->unicode;
        $this->uniRanges = [...$this->uniRanges, ...$parent->uniRanges];
        $this->cid += $parent->cid;
        $this->cidRanges = [...$this->cidRanges, ...$parent->cidRanges];
        foreach ($parent->codespace as $n => $ranges) {
            $this->codespace[$n] = [...($this->codespace[$n] ?? []), ...$ranges];
        }
    }

    /**
     * Split a byte string into character codes using the codespace ranges.
     * @return list<int>
     */
    public function split(string $bytes, int $defaultWidth): array
    {
        $len = strlen($bytes);
        if ($this->codespace === []) {
            if ($defaultWidth === 2) {
                if ($len % 2 === 1) {
                    $bytes .= "\0";
                }
                return array_values(unpack('n*', $bytes) ?: []);
            }
            return array_values(unpack('C*', $bytes) ?: []);
        }
        if (count($this->codespace) === 1 && isset($this->codespace[2]) && $len % 2 === 0) {
            return array_values(unpack('n*', $bytes) ?: []);
        }
        $out = [];
        $i = 0;
        $min = min(array_keys($this->codespace));
        while ($i < $len) {
            $code = 0;
            $taken = 0;
            for ($n = 1; $n <= 4 && $i + $n <= $len; $n++) {
                $code = ($code << 8) | ord($bytes[$i + $n - 1]);
                foreach ($this->codespace[$n] ?? [] as [$lo, $hi]) {
                    if ($code >= $lo && $code <= $hi) {
                        $taken = $n;
                        break 2;
                    }
                }
            }
            if ($taken === 0) {
                $taken = min($min, $len - $i);
                $code = 0;
                for ($n = 0; $n < $taken; $n++) {
                    $code = ($code << 8) | ord($bytes[$i + $n]);
                }
            }
            $out[] = $code;
            $i += $taken;
        }
        return $out;
    }

    private static function int(string $bytes): int
    {
        $v = 0;
        $n = min(strlen($bytes), 7);
        for ($i = 0; $i < $n; $i++) {
            $v = ($v << 8) | ord($bytes[$i]);
        }
        return $v;
    }

    private static function increment(string $utf16, int $by): string
    {
        $len = strlen($utf16);
        if ($by === 0 || $len === 0) {
            return $utf16;
        }
        $tailLen = min(2, $len);
        $tail = self::int(substr($utf16, -$tailLen)) + $by;
        return substr($utf16, 0, $len - $tailLen) . ($tailLen === 2 ? pack('n', $tail & 0xFFFF) : chr($tail & 0xFF));
    }

    private static function utf16(string $bytes): string
    {
        if ($bytes === '') {
            return '';
        }
        if (strlen($bytes) === 1) {
            return Encodings::PDF_DOC[ord($bytes)];
        }
        if (strlen($bytes) % 2 === 1) {
            $bytes = "\0" . $bytes;
        }
        return (string) @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
    }
}
