<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * Pure-PHP PDF reader (no external binaries): cross-reference tables and streams, object
 * streams, incremental updates (/Prev, hybrid /XRefStm), broken-xref recovery, the standard
 * security handler, the page tree with inherited attributes, metadata (/Info + XMP),
 * link annotations and image XObjects. Text extraction lives in {@see TextExtractor}.
 */
final class Document
{
    public readonly string $version;
    public Dict $trailer;
    public bool $encrypted = false;
    public string $encryption = '';
    /** @var list<string> non-fatal problems met while reading */
    public array $warnings = [];

    /** @var array<int, array{0: int, 1: int, 2: int}> num => [type 0|1|2, offset|objstm, gen|index] */
    private array $xref = [];
    /** @var array<int, mixed> */
    private array $cache = [];
    /** @var array<int, true> */
    private array $loading = [];
    /** @var array<int, int>|null */
    private ?array $scanned = null;
    private int $base;
    private ?Security $security = null;
    private int $encryptNum = -1;
    /** @var array<int, array{0: string, 1: array<int, int>, 2: int}> */
    private array $objStms = [];
    /** @var list<Page>|null */
    private ?array $pages = null;
    /** @var array<string, array{0: mixed, 1: Font}> */
    private array $fonts = [];
    private float $deadline;

    public function __construct(
        public readonly string $data,
        public readonly int $maxStreamBytes = 64 * 1024 * 1024,
        float $maxSeconds = 0.0,
        string $password = '',
    ) {
        $this->deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : INF;
        $head = strpos(substr($data, 0, 4096), '%PDF-');
        $this->base = $head === false ? 0 : $head;
        $this->version = preg_match('/%PDF-(\d\.\d)/', substr($data, $this->base, 16), $m) ? $m[1] : '';
        if ($head === false && !str_contains(substr($data, 0, 65536), ' obj')) {
            throw new PdfException('not a PDF file');
        }
        $this->trailer = new Dict();
        $this->loadXref();
        $this->setupSecurity($password);
    }

    public static function open(string $path, int $maxBytes = 256 * 1024 * 1024, int $maxStreamBytes = 64 * 1024 * 1024, float $maxSeconds = 0.0, string $password = ''): self
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new PdfException('cannot read ' . $path);
        }
        if ($size > $maxBytes) {
            throw new LimitExceeded('file is ' . $size . ' bytes, limit ' . $maxBytes, 'bytes');
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new PdfException('cannot read ' . $path);
        }
        return new self($data, $maxStreamBytes, $maxSeconds, $password);
    }

    public function checkTime(): void
    {
        if (microtime(true) > $this->deadline) {
            throw new LimitExceeded('time limit exceeded', 'seconds');
        }
    }

    // ---- typed access helpers -------------------------------------------------------

    public function resolve(mixed $v): mixed
    {
        $hops = 0;
        while ($v instanceof Ref && $hops++ < 32) {
            $v = $this->get($v->num);
        }
        return $v;
    }

    public function dictOf(mixed $v): ?Dict
    {
        $v = $this->resolve($v);
        return $v instanceof Dict ? $v : ($v instanceof Stream ? $v->dict : null);
    }

    public function streamOf(mixed $v): ?Stream
    {
        $v = $this->resolve($v);
        return $v instanceof Stream ? $v : null;
    }

    /** @return list<mixed> */
    public function listOf(mixed $v): array
    {
        $v = $this->resolve($v);
        return is_array($v) ? array_values($v) : [];
    }

    public function intOf(mixed $v, int $default = 0): int
    {
        $v = $this->resolve($v);
        return is_int($v) ? $v : (is_float($v) ? (int) $v : $default);
    }

    public function numOf(mixed $v, float $default = 0.0): float
    {
        $v = $this->resolve($v);
        return is_int($v) || is_float($v) ? (float) $v : $default;
    }

    public function nameOf(mixed $v): ?string
    {
        $v = $this->resolve($v);
        return $v instanceof Name ? $v->name : null;
    }

    public function stringOf(mixed $v): ?string
    {
        $v = $this->resolve($v);
        return is_string($v) ? $v : null;
    }

    /** @return list<float> */
    public function numbers(mixed $v): array
    {
        $out = [];
        foreach ($this->listOf($v) as $x) {
            $out[] = $this->numOf($x);
        }
        return $out;
    }

    // ---- objects -------------------------------------------------------------------

    public function get(int $num): mixed
    {
        if (array_key_exists($num, $this->cache)) {
            return $this->cache[$num];
        }
        if (isset($this->loading[$num])) {
            return null;
        }
        $this->loading[$num] = true;
        try {
            $v = $this->load($num);
        } catch (LimitExceeded $e) {
            throw $e;
        } catch (PdfException $e) {
            $this->warn('object ' . $num . ': ' . $e->getMessage());
            $v = null;
        } finally {
            unset($this->loading[$num]);
        }
        if (!$v instanceof Stream) {
            $this->cache[$num] = $v;
        }
        return $v;
    }

    private function load(int $num): mixed
    {
        $entry = $this->xref[$num] ?? null;
        if ($entry === null) {
            $off = $this->scan()[$num] ?? null;
            if ($off === null) {
                return null;
            }
            $entry = [1, $off, 0];
        }
        if ($entry[0] === 2) {
            return $this->fromObjStm($entry[1], $entry[2], $num);
        }
        if ($entry[0] !== 1) {
            return null;
        }
        $obj = $this->parseObjectAt($entry[1]);
        if ($obj === null || $obj[0] !== $num) {
            $obj = $this->parseObjectAt($entry[1] + $this->base);
        }
        if ($obj === null || $obj[0] !== $num) {
            $off = $this->scan()[$num] ?? null;
            $obj = $off !== null ? $this->parseObjectAt($off) : null;
        }
        if ($obj === null) {
            return null;
        }
        [, $gen, $value] = $obj;
        if ($this->security !== null && $num !== $this->encryptNum) {
            $value = $this->decryptStrings($value, $num, $gen);
        }
        return $value;
    }

    private function decryptStrings(mixed $v, int $num, int $gen): mixed
    {
        if (is_string($v)) {
            return $this->security?->decryptString($v, $num, $gen) ?? $v;
        }
        if ($v instanceof Dict) {
            foreach ($v->items as $k => $x) {
                if (is_string($x) || is_array($x) || $x instanceof Dict) {
                    $v->items[$k] = $this->decryptStrings($x, $num, $gen);
                }
            }
            return $v;
        }
        if ($v instanceof Stream) {
            $this->decryptStrings($v->dict, $num, $gen);
            return $v;
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = $this->decryptStrings($x, $num, $gen);
            }
        }
        return $v;
    }

    /** @return array{0: int, 1: int, 2: mixed}|null */
    private function parseObjectAt(int $offset): ?array
    {
        if ($offset < 0 || $offset >= strlen($this->data)) {
            return null;
        }
        if (!preg_match('/\G[\s\0]*(\d+)[\s\0]+(\d+)[\s\0]+obj(?![A-Za-z])/', $this->data, $m, 0, $offset)) {
            return null;
        }
        $num = (int) $m[1];
        $gen = (int) $m[2];
        $lx = new Lexer($this->data, $offset + strlen($m[0]));
        $value = $lx->value(true);
        if ($value instanceof Dict) {
            $lx->skipWs();
            if (substr_compare($this->data, 'stream', $lx->pos, 6) === 0) {
                $value = new Stream($value, $this->streamData($value, $lx->pos + 6, $num), $num, $gen);
            }
        }
        return [$num, $gen, $value];
    }

    private function streamData(Dict $dict, int $p, int $selfNum): string
    {
        $d = $this->data;
        if (($d[$p] ?? '') === "\r") {
            $p++;
        }
        if (($d[$p] ?? '') === "\n") {
            $p++;
        }
        $length = $dict->get('Length');
        if ($length instanceof Ref) {
            $length = $length->num === $selfNum ? null : $this->get($length->num);
        }
        if (is_int($length) && $length >= 0 && $p + $length <= strlen($d)) {
            if (preg_match('/\G\s*endstream/', $d, $mm, 0, $p + $length)) {
                return substr($d, $p, $length);
            }
        }
        $end = strpos($d, 'endstream', $p);
        if ($end === false) {
            $end = strpos($d, 'endobj', $p);
            $end = $end === false ? strlen($d) : $end;
        }
        $raw = substr($d, $p, $end - $p);
        if (str_ends_with($raw, "\r\n")) {
            return substr($raw, 0, -2);
        }
        return str_ends_with($raw, "\n") || str_ends_with($raw, "\r") ? substr($raw, 0, -1) : $raw;
    }

    private function fromObjStm(int $stmNum, int $index, int $num): mixed
    {
        $stm = $this->objStm($stmNum);
        if ($stm === null) {
            return null;
        }
        [$data, $map, $first] = $stm;
        $off = $map[$num] ?? null;
        if ($off === null) {
            $offsets = array_values($map);
            $off = $offsets[$index] ?? null;
            if ($off === null) {
                return null;
            }
        }
        return (new Lexer($data, $first + $off))->value(true);
    }

    /** @return array{0: string, 1: array<int, int>, 2: int}|null */
    private function objStm(int $stmNum): ?array
    {
        if (isset($this->objStms[$stmNum])) {
            return $this->objStms[$stmNum];
        }
        $stream = $this->streamOf($this->get($stmNum));
        if ($stream === null) {
            return null;
        }
        try {
            $data = $this->decode($stream);
        } catch (PdfException $e) {
            if ($e instanceof LimitExceeded && $e->kind === 'seconds') {
                throw $e;
            }
            $this->warn('object stream ' . $stmNum . ': ' . $e->getMessage());
            return null;
        }
        $n = $this->intOf($stream->dict->get('N'));
        $first = $this->intOf($stream->dict->get('First'));
        $lx = new Lexer(substr($data, 0, $first));
        $map = [];
        for ($i = 0; $i < $n && !$lx->atEnd(); $i++) {
            $objNum = $lx->value(false);
            $off = $lx->value(false);
            if (!is_int($objNum) || !is_int($off)) {
                break;
            }
            $map[$objNum] = $off;
        }
        if (count($this->objStms) >= 8) {
            array_shift($this->objStms);
        }
        return $this->objStms[$stmNum] = [$data, $map, $first];
    }

    // ---- cross-reference -----------------------------------------------------------

    private function loadXref(): void
    {
        $d = $this->data;
        $tailStart = max(0, strlen($d) - 2048);
        $pos = strrpos(substr($d, $tailStart), 'startxref');
        $offset = null;
        if ($pos !== false && preg_match('/\Gstartxref\s+(\d+)/', $d, $m, 0, $tailStart + $pos)) {
            $offset = (int) $m[1];
        }
        $ok = $offset !== null;
        $visited = [];
        $trailer = null;
        while ($offset !== null && !isset($visited[$offset]) && count($visited) < 1024) {
            $visited[$offset] = true;
            $section = $this->readXrefSection($offset);
            if ($section === null && $this->base > 0) {
                $section = $this->readXrefSection($offset + $this->base);
            }
            if ($section === null) {
                $ok = false;
                break;
            }
            if ($trailer === null) {
                $trailer = $section;
            } else {
                $trailer->items += $section->items;
            }
            $stm = $section->get('XRefStm');
            if (is_int($stm) && !isset($visited[$stm])) {
                $visited[$stm] = true;
                $this->readXrefSection($stm);
            }
            $prev = $section->get('Prev');
            $offset = is_int($prev) || is_float($prev) ? (int) $prev : null;
        }
        if ($trailer !== null) {
            $trailer->items = array_diff_key($trailer->items, ['Prev' => 1, 'XRefStm' => 1]);
            $this->trailer = $trailer;
        }
        if (!$ok || $trailer === null || $this->dictOf($this->trailer->get('Root')) === null) {
            if ($ok) {
                $this->warn('cross-reference table has no usable /Root; rebuilding');
            } else {
                $this->warn('broken cross-reference table; rebuilding by scanning objects');
            }
            $this->rebuild();
        }
    }

    private function readXrefSection(int $offset): ?Dict
    {
        $d = $this->data;
        if (preg_match('/\G\s*xref/', $d, $m, 0, $offset)) {
            return $this->readXrefTable($offset + strlen($m[0]));
        }
        $obj = $this->parseObjectAt($offset);
        if ($obj === null || !$obj[2] instanceof Stream) {
            return null;
        }
        $stream = $obj[2];
        $dict = $stream->dict;
        $w = $this->numbers($dict->get('W'));
        if (count($w) < 3) {
            return null;
        }
        [$w0, $w1, $w2] = [(int) $w[0], (int) $w[1], (int) $w[2]];
        $rowLen = $w0 + $w1 + $w2;
        if ($rowLen <= 0 || $w0 > 8 || $w1 > 8 || $w2 > 8) {
            return null;
        }
        try {
            [$data] = Filters::decode($stream->raw, $this->filterChain($dict), $this->maxStreamBytes);
        } catch (PdfException) {
            return null;
        }
        $index = $this->numbers($dict->get('Index'));
        if ($index === []) {
            $index = [0.0, (float) $this->intOf($dict->get('Size'))];
        }
        $pos = 0;
        $len = strlen($data);
        for ($i = 0; $i + 1 < count($index); $i += 2) {
            $start = (int) $index[$i];
            $count = (int) $index[$i + 1];
            for ($k = 0; $k < $count && $pos + $rowLen <= $len; $k++) {
                $type = $w0 === 0 ? 1 : self::be($data, $pos, $w0);
                $f2 = self::be($data, $pos + $w0, $w1);
                $f3 = self::be($data, $pos + $w0 + $w1, $w2);
                $pos += $rowLen;
                $num = $start + $k;
                if (!isset($this->xref[$num])) {
                    $this->xref[$num] = match ($type) {
                        1 => [1, $f2, $f3],
                        2 => [2, $f2, $f3],
                        default => [0, 0, 0],
                    };
                }
            }
        }
        return $dict;
    }

    private static function be(string $s, int $pos, int $n): int
    {
        $v = 0;
        for ($i = 0; $i < $n; $i++) {
            $v = ($v << 8) | ord($s[$pos + $i]);
        }
        return $v;
    }

    private function readXrefTable(int $p): ?Dict
    {
        $d = $this->data;
        while (preg_match('/\G\s*(\d+)\s+(\d+)[ \t]*[\r\n]/', $d, $m, 0, $p)) {
            $p += strlen($m[0]);
            $start = (int) $m[1];
            $count = (int) $m[2];
            for ($i = 0; $i < $count; $i++) {
                if (!preg_match('/\G\s*(\d{1,10})\s+(\d{1,5})\s+([nf])/', $d, $e, 0, $p)) {
                    break;
                }
                $p += strlen($e[0]);
                if ($i === 0 && $start === 1 && $e[3] === 'f' && $e[2] === '65535') {
                    $start = 0; // common writer bug: subsection says 1 but lists object 0
                }
                $num = $start + $i;
                if (!isset($this->xref[$num])) {
                    $this->xref[$num] = $e[3] === 'n' ? [1, (int) $e[1], (int) $e[2]] : [0, 0, 0];
                }
            }
        }
        $t = strpos($d, 'trailer', $p);
        if ($t === false || $t - $p > 4096) {
            return null;
        }
        $dict = (new Lexer($d, $t + 7))->value(true);
        return $dict instanceof Dict ? $dict : null;
    }

    /** @return array<int, int> object number => offset of its last definition */
    private function scan(): array
    {
        if ($this->scanned !== null) {
            return $this->scanned;
        }
        $this->scanned = [];
        if (preg_match_all('/(?<![0-9])(\d{1,10})[ \t\r\n\0]+(\d{1,5})[ \t\r\n\0]+obj(?![A-Za-z])/', $this->data, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => [$num, $off]) {
                $this->scanned[(int) $num] = (int) $m[0][$i][1];
            }
        }
        return $this->scanned;
    }

    private function rebuild(): void
    {
        $this->cache = [];
        $this->objStms = [];
        $this->xref = [];
        foreach ($this->scan() as $num => $off) {
            $this->xref[$num] = [1, $off, 0];
        }
        $d = $this->data;
        $trailer = new Dict();
        // classic trailers (last one wins) and cross-reference stream dictionaries
        if (preg_match_all('/trailer[\s\0]*<</', $d, $tm, PREG_OFFSET_CAPTURE)) {
            foreach ($tm[0] as [, $off]) {
                $t = (new Lexer($d, $off + 7))->value(true);
                if ($t instanceof Dict) {
                    $trailer->items = $t->items + $trailer->items;
                }
            }
        }
        $catalog = null;
        foreach ($this->scanned ?? [] as $num => $off) {
            $head = substr($d, $off, 600);
            if (str_contains($head, '/ObjStm')) {
                $stm = $this->objStm($num);
                $i = 0;
                foreach ($stm[1] ?? [] as $inner => $_) {
                    if (!isset($this->scanned[$inner])) {
                        $this->xref[$inner] ??= [2, $num, $i];
                    }
                    $i++;
                }
            } elseif (str_contains($head, '/XRef') && preg_match('#/Type\s*/XRef#', $head)) {
                $obj = $this->parseObjectAt($off);
                if ($obj !== null && $obj[2] instanceof Stream) {
                    $trailer->items = array_intersect_key($obj[2]->dict->items, ['Root' => 1, 'Info' => 1, 'ID' => 1, 'Encrypt' => 1]) + $trailer->items;
                }
            }
        }
        if ($this->dictOf($trailer->get('Root')) === null) {
            unset($trailer->items['Root']);
            foreach (array_keys($this->xref) as $num) {
                $obj = $this->get($num);
                if ($obj instanceof Dict && $obj->name('Type') === 'Catalog') {
                    $catalog = $num;
                }
            }
            if ($catalog !== null) {
                $trailer->items['Root'] = new Ref($catalog);
            }
        }
        $this->cache = [];
        $this->trailer = $trailer;
    }

    // ---- encryption ----------------------------------------------------------------

    private function setupSecurity(string $password): void
    {
        $enc = $this->trailer->get('Encrypt');
        if ($enc === null) {
            return;
        }
        if ($enc instanceof Ref) {
            $this->encryptNum = $enc->num;
        }
        $dict = $this->dictOf($enc);
        if ($dict === null) {
            return;
        }
        $this->encrypted = true;
        $ids = $this->listOf($this->trailer->get('ID'));
        $id0 = is_string($ids[0] ?? null) ? $ids[0] : '';
        $this->security = Security::open($dict, $id0, $password, fn (mixed $v): mixed => $this->resolve($v));
        $this->encryption = $this->security->description;
        $this->cache = [];
        $this->objStms = [];
    }

    // ---- streams -------------------------------------------------------------------

    /** @return list<array{0: string, 1: array<string, int>}> */
    public function filterChain(Dict $dict): array
    {
        $filters = $this->resolve($dict->get('Filter') ?? $dict->get('F'));
        $params = $this->resolve($dict->get('DecodeParms') ?? $dict->get('DP'));
        $filters = $filters instanceof Name ? [$filters] : (is_array($filters) ? $filters : []);
        $params = is_array($params) ? array_values($params) : [$params];
        $chain = [];
        foreach (array_values($filters) as $i => $f) {
            $name = $this->nameOf($f);
            if ($name === null) {
                continue;
            }
            $p = [];
            $pd = $this->dictOf($params[$i] ?? null);
            if ($pd !== null) {
                foreach ($pd->items as $k => $v) {
                    $v = $this->resolve($v);
                    if (is_int($v) || is_bool($v)) {
                        $p[$k] = (int) $v;
                    }
                }
            }
            $chain[] = [$name, $p];
        }
        return $chain;
    }

    public function decode(Stream $s): string
    {
        return $this->decodeImage($s)[0];
    }

    /** @return array{0: string, 1: ?string} bytes and the image codec still to apply (DCTDecode...) */
    public function decodeImage(Stream $s): array
    {
        $this->checkTime();
        $raw = $s->raw;
        if ($this->security !== null && !$s->decrypted && $s->num !== $this->encryptNum) {
            $type = $s->dict->name('Type');
            $chain = $this->filterChain($s->dict);
            $identityCrypt = $chain !== [] && $chain[0][0] === 'Crypt';
            if ($type !== 'XRef' && !$identityCrypt && !($type === 'Metadata' && !$this->security->encryptMetadata)) {
                $raw = $this->security->decryptStream($raw, $s->num, $s->gen);
            }
        }
        return Filters::decode($raw, $this->filterChain($s->dict), $this->maxStreamBytes);
    }

    public function warn(string $message): void
    {
        if (count($this->warnings) < 100) {
            $this->warnings[] = $message;
        }
    }

    // ---- pages ---------------------------------------------------------------------

    public function catalog(): ?Dict
    {
        return $this->dictOf($this->trailer->get('Root'));
    }

    /** @return list<Page> */
    public function pages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $this->pages = [];
        $root = $this->catalog();
        if ($root !== null) {
            $visited = [];
            $this->walk($root->get('Pages'), null, [0.0, 0.0, 612.0, 792.0], 0, 0, $visited);
        }
        if ($this->pages === []) {
            // damaged page tree: fall back to every /Type /Page object in file order
            $nums = array_keys($this->xref);
            sort($nums);
            foreach ($nums as $num) {
                $obj = $this->get($num);
                if ($obj instanceof Dict && $obj->name('Type') === 'Page') {
                    $this->pages[] = $this->makePage($obj, $num, null, [0.0, 0.0, 612.0, 792.0], 0);
                }
            }
            if ($this->pages !== []) {
                $this->warn('page tree unusable; pages recovered by scanning');
            }
        }
        return $this->pages ?? [];
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $box
     * @param array<int|string, true> $visited
     */
    private function walk(mixed $node, ?Dict $resources, array $box, int $rotate, int $depth, array &$visited): void
    {
        if ($depth > 64 || count($this->pages ?? []) >= 100_000) {
            return;
        }
        $num = $node instanceof Ref ? $node->num : 0;
        $dict = $this->dictOf($node);
        if ($dict === null) {
            return;
        }
        $key = $num > 0 ? $num : 'o' . spl_object_id($dict);
        if (isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;
        $res = $this->dictOf($dict->get('Resources')) ?? $resources;
        $mb = $this->box($dict->get('MediaBox')) ?? $box;
        $rot = $dict->has('Rotate') ? $this->intOf($dict->get('Rotate')) : $rotate;
        $kids = $dict->get('Kids');
        $type = $dict->name('Type');
        if ($type === 'Pages' || ($type !== 'Page' && $kids !== null)) {
            foreach ($this->listOf($kids) as $kid) {
                $this->walk($kid, $res, $mb, $rot, $depth + 1, $visited);
            }
            return;
        }
        $this->pages[] = $this->makePage($dict, $num, $res, $mb, $rot);
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $box */
    private function makePage(Dict $dict, int $num, ?Dict $resources, array $box, int $rotate): Page
    {
        return new Page(
            $dict,
            $this->dictOf($dict->get('Resources')) ?? $resources,
            $this->box($dict->get('CropBox')) ?? $this->box($dict->get('MediaBox')) ?? $box,
            ((($dict->has('Rotate') ? $this->intOf($dict->get('Rotate')) : $rotate) % 360) + 360) % 360,
            $num,
        );
    }

    /** @return array{0: float, 1: float, 2: float, 3: float}|null */
    public function box(mixed $v): ?array
    {
        $n = $this->numbers($v);
        if (count($n) < 4) {
            return null;
        }
        return [min($n[0], $n[2]), min($n[1], $n[3]), max($n[0], $n[2]), max($n[1], $n[3])];
    }

    /** Concatenated, decoded content streams of a page. */
    public function contents(Page $page): string
    {
        $c = $this->resolve($page->dict->get('Contents'));
        $streams = $c instanceof Stream ? [$c] : [];
        if (is_array($c)) {
            foreach ($c as $item) {
                $s = $this->streamOf($item);
                if ($s !== null) {
                    $streams[] = $s;
                }
            }
        }
        $out = '';
        foreach ($streams as $s) {
            $out .= $this->safeDecode($s) . "\n";
        }
        return $out;
    }

    /** Decode, turning per-stream failures (bad filter, size limit) into warnings. */
    public function safeDecode(Stream $s): string
    {
        try {
            return $this->decode($s);
        } catch (LimitExceeded $e) {
            if ($e->kind === 'seconds') {
                throw $e;
            }
            $this->warn('stream ' . $s->num . ': ' . $e->getMessage());
        } catch (PdfException $e) {
            $this->warn('stream ' . $s->num . ': ' . $e->getMessage());
        }
        return '';
    }

    public function font(mixed $ref): ?Font
    {
        $key = $ref instanceof Ref ? 'r' . $ref->num : null;
        $dict = $this->dictOf($ref);
        if ($dict === null) {
            return null;
        }
        $key ??= 'o' . spl_object_id($dict);
        if (isset($this->fonts[$key])) {
            return $this->fonts[$key][1];
        }
        if (count($this->fonts) > 512) {
            $this->fonts = [];
        }
        $font = Font::fromDict($this, $dict);
        $this->fonts[$key] = [$dict, $font];
        return $font;
    }

    // ---- metadata, links, images -----------------------------------------------------

    /** @return array<string, string> title, author, subject, keywords, creator, producer, created, modified */
    public function metadata(): array
    {
        $out = [];
        $info = $this->dictOf($this->trailer->get('Info'));
        if ($info !== null) {
            foreach (['Title' => 'title', 'Author' => 'author', 'Subject' => 'subject', 'Keywords' => 'keywords', 'Creator' => 'creator', 'Producer' => 'producer', 'CreationDate' => 'created', 'ModDate' => 'modified'] as $key => $name) {
                $v = $this->resolve($info->get($key));
                if (is_string($v)) {
                    $v = trim(Encodings::textString($v));
                    if ($v !== '') {
                        $out[$name] = $name === 'created' || $name === 'modified' ? (self::date($v) ?? $v) : $v;
                    }
                }
            }
        }
        $meta = $this->streamOf($this->catalog()?->get('Metadata'));
        if ($meta !== null) {
            $xmp = $this->safeDecode($meta);
            foreach (self::xmp($xmp) as $k => $v) {
                $out[$k] ??= $v;
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    public static function xmp(string $xml): array
    {
        $out = [];
        $grab = static function (string $tag) use ($xml): ?string {
            $q = preg_quote($tag, '#');
            if (preg_match('#<' . $q . '(?:\s[^>]*)?>(.*?)</' . $q . '>#s', $xml, $m)) {
                $inner = $m[1];
                if (preg_match_all('#<rdf:li(?:\s[^>]*)?>(.*?)</rdf:li>#s', $inner, $li)) {
                    $inner = implode(', ', $li[1]);
                }
                $v = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                return $v === '' ? null : $v;
            }
            if (preg_match('#\s' . $q . '="([^"]*)"#', $xml, $m)) {
                $v = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
                return $v === '' ? null : $v;
            }
            return null;
        };
        foreach (['title' => 'dc:title', 'author' => 'dc:creator', 'subject' => 'dc:description', 'keywords' => 'pdf:Keywords', 'creator' => 'xmp:CreatorTool', 'producer' => 'pdf:Producer', 'created' => 'xmp:CreateDate', 'modified' => 'xmp:ModifyDate'] as $k => $tag) {
            $v = $grab($tag);
            if ($v !== null) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** PDF date (D:YYYYMMDDHHmmSSOHH'mm') → ISO 8601; null when not a PDF date. */
    public static function date(string $s): ?string
    {
        if (!preg_match("/^(?:D:)?\\s*(\\d{4})(\\d{2})?(\\d{2})?(\\d{2})?(\\d{2})?(\\d{2})?\\s*(?:([Zz+-])\\s*(\\d{2})?'?\\s*(\\d{2})?'?)?/", $s, $m)) {
            return null;
        }
        $iso = sprintf('%s-%s-%sT%s:%s:%s', $m[1], ($m[2] ?? '') ?: '01', ($m[3] ?? '') ?: '01', ($m[4] ?? '') ?: '00', ($m[5] ?? '') ?: '00', ($m[6] ?? '') ?: '00');
        $sign = $m[7] ?? '';
        if ($sign === 'Z' || $sign === 'z') {
            $iso .= ($m[8] ?? '') !== '' && $m[8] !== '00' ? '+' . $m[8] . ':' . (($m[9] ?? '') ?: '00') : 'Z';
        } elseif ($sign !== '') {
            $iso .= $sign . (($m[8] ?? '') ?: '00') . ':' . (($m[9] ?? '') ?: '00');
        }
        return $iso;
    }

    /** @return list<string> URIs of /URI link actions on the page (internal /Dest links ignored). */
    public function links(Page $page): array
    {
        $out = [];
        foreach ($this->listOf($page->dict->get('Annots')) as $annot) {
            $a = $this->dictOf($annot);
            $action = $a === null ? null : $this->dictOf($a->get('A'));
            if ($action === null || $this->nameOf($action->get('S')) !== 'URI') {
                continue;
            }
            $uri = $this->stringOf($action->get('URI'));
            if ($uri !== null) {
                $uri = trim(Encodings::textString($uri));
                if ($uri !== '') {
                    $out[] = $uri;
                }
            }
        }
        return $out;
    }

    /**
     * Image XObjects reachable from the page resources (also inside Form XObjects).
     * @return array<string, Stream> key "num:name"
     */
    public function images(Page $page): array
    {
        $out = [];
        $seen = [];
        $this->collectImages($page->resources, $out, $seen, 0);
        return $out;
    }

    /**
     * @param array<string, Stream> $out
     * @param array<int|string, true> $seen
     */
    private function collectImages(?Dict $resources, array &$out, array &$seen, int $depth): void
    {
        if ($resources === null || $depth > 8) {
            return;
        }
        $xobjects = $this->dictOf($resources->get('XObject'));
        foreach ($xobjects->items ?? [] as $name => $ref) {
            $key = $ref instanceof Ref ? $ref->num : 'o' . $name . $depth;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $s = $this->streamOf($ref);
            if ($s === null) {
                continue;
            }
            $subtype = $s->dict->name('Subtype');
            if ($subtype === 'Image') {
                $out[$s->num . ':' . $name] = $s;
            } elseif ($subtype === 'Form') {
                $this->collectImages($this->dictOf($s->dict->get('Resources')), $out, $seen, $depth + 1);
            }
        }
    }
}
