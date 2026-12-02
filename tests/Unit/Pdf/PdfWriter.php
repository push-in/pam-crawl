<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Pdf;

/**
 * Tiny PDF writer for tests: classic xref tables, xref streams (PNG-predicted), object streams,
 * incremental updates and the standard security handler (RC4 R3, AES-128 R4, AES-256 R6).
 * Strings that must be encrypted are written with {@see self::str()} markers.
 */
final class PdfWriter
{
    private const string PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /** @var array<int, string> */
    private array $objects = [];
    /** @var array<int, array{0: string, 1: string}> stream objects: dict, data */
    private array $streams = [];
    private int $next = 1;
    private string $fileKey = '';
    private string $cipher = '';
    private string $id = '0123456789abcdef';

    public function reserve(): int
    {
        return $this->next++;
    }

    public function add(string $body, ?int $num = null): int
    {
        $num ??= $this->reserve();
        $this->objects[$num] = $body;
        return $num;
    }

    /** Stream object; $dict without /Length (added on write). */
    public function stream(string $dict, string $data, ?int $num = null): int
    {
        $num ??= $this->reserve();
        $this->streams[$num] = [$dict, $data];
        return $num;
    }

    /** Text-string marker, replaced on write by a (possibly encrypted) hex string. */
    public static function str(string $s): string
    {
        return "\x01" . base64_encode($s) . "\x02";
    }

    /**
     * @param 'table'|'xrefstream'|'objstm' $mode
     * @param array{mode?: string, owner?: string, user?: string} $encrypt mode rc4|aes128|aes256
     */
    public function build(int $root, ?int $info = null, string $mode = 'table', array $encrypt = []): string
    {
        $trailerExtra = '';
        if ($encrypt !== []) {
            $encNum = $this->setupEncryption($encrypt['mode'] ?? 'rc4', $encrypt['owner'] ?? 'owner', $encrypt['user'] ?? '');
            $trailerExtra .= ' /Encrypt ' . $encNum . ' 0 R';
        }
        $trailerExtra .= ' /ID [<' . bin2hex($this->id) . '> <' . bin2hex($this->id) . '>]';
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        $inStream = [];
        $objStmNum = null;
        if ($mode === 'objstm') {
            $objStmNum = $this->reserve();
            $header = '';
            $body = '';
            $i = 0;
            foreach ($this->objects as $num => $text) {
                if (isset($this->encNum) && $num === $this->encNum) {
                    continue;
                }
                $header .= $num . ' ' . strlen($body) . ' ';
                $body .= $this->render($text, $num) . "\n";
                $inStream[$num] = [$objStmNum, $i++];
            }
            $data = (string) gzcompress($header . $body);
            $this->streams[$objStmNum] = ['/Type /ObjStm /N ' . count($inStream) . ' /First ' . strlen($header) . ' /Filter /FlateDecode', $data];
            $this->streams[$objStmNum][2] = 'raw';
        }
        $nums = array_unique([...array_keys($this->objects), ...array_keys($this->streams)]);
        sort($nums);
        foreach ($nums as $num) {
            if (isset($inStream[$num])) {
                continue;
            }
            $offsets[$num] = strlen($out);
            $out .= $num . " 0 obj\n" . $this->objectBody($num) . "\nendobj\n";
        }
        $size = max($nums) + 1;
        if ($mode === 'table') {
            $xref = strlen($out);
            $out .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
            for ($n = 1; $n < $size; $n++) {
                $out .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 00000 f \n";
            }
            $out .= 'trailer << /Size ' . $size . ' /Root ' . $root . ' 0 R' . ($info !== null ? ' /Info ' . $info . ' 0 R' : '') . $trailerExtra . " >>\nstartxref\n" . $xref . "\n%%EOF\n";
            return $out;
        }
        // cross-reference stream, PNG Up predictor (12), W [1 4 2]
        $xrefNum = $size;
        $size++;
        $xrefOffset = strlen($out);
        $offsets[$xrefNum] = $xrefOffset;
        $rows = '';
        $prev = str_repeat("\0", 7);
        for ($n = 0; $n < $size; $n++) {
            if (isset($inStream[$n])) {
                $row = pack('CNn', 2, $inStream[$n][0], $inStream[$n][1]);
            } elseif (isset($offsets[$n])) {
                $row = pack('CNn', 1, $offsets[$n], 0);
            } else {
                $row = pack('CNn', 0, 0, $n === 0 ? 65535 : 0);
            }
            $up = '';
            for ($k = 0; $k < 7; $k++) {
                $up .= chr((ord($row[$k]) - ord($prev[$k])) & 0xFF);
            }
            $rows .= "\x02" . $up;
            $prev = $row;
        }
        $data = (string) gzcompress($rows);
        $out .= $xrefNum . " 0 obj\n<< /Type /XRef /Size " . $size . ' /W [1 4 2] /Root ' . $root . ' 0 R' . ($info !== null ? ' /Info ' . $info . ' 0 R' : '') . $trailerExtra
            . ' /Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 7 >> /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream\nendobj\n";
        return $out . "startxref\n" . $xrefOffset . "\n%%EOF\n";
    }

    /** Append an incremental update replacing/adding objects (classic xref with /Prev). */
    public static function update(string $pdf, array $objects, int $root, int $size): string
    {
        preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $m);
        $prev = (int) $m[1];
        $out = $pdf;
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 1\n0000000000 65535 f \n";
        foreach ($offsets as $num => $off) {
            $out .= $num . " 1\n" . sprintf("%010d 00000 n \n", $off);
        }
        return $out . 'trailer << /Size ' . $size . ' /Root ' . $root . ' 0 R /Prev ' . $prev . " >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    private ?int $encNum = null;

    private function objectBody(int $num): string
    {
        if (!isset($this->streams[$num])) {
            return $this->render($this->objects[$num], $num);
        }
        [$dict, $data] = $this->streams[$num];
        $raw = ($this->streams[$num][2] ?? '') === 'raw';
        if ($this->cipher !== '' && !$raw && !str_contains($dict, '/XRef')) {
            $data = $this->encrypt($data, $num);
        }
        return '<< ' . $this->render($dict, $num) . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }

    private function render(string $text, int $num): string
    {
        return preg_replace_callback("/\x01([^\x02]*)\x02/", function (array $m) use ($num): string {
            $s = (string) base64_decode($m[1]);
            if ($this->cipher !== '' && $num !== $this->encNum) {
                $s = $this->encrypt($s, $num);
            }
            return '<' . bin2hex($s) . '>';
        }, $text) ?? $text;
    }

    private function encrypt(string $data, int $num): string
    {
        if ($this->cipher === 'aes256') {
            $iv = random_bytes(16);
            return $iv . openssl_encrypt($data, 'aes-256-cbc', $this->fileKey, OPENSSL_RAW_DATA, $iv);
        }
        $n = strlen($this->fileKey);
        $key = substr(md5($this->fileKey . substr(pack('V', $num), 0, 3) . "\0\0" . ($this->cipher === 'aes128' ? 'sAlT' : ''), true), 0, min($n + 5, 16));
        if ($this->cipher === 'aes128') {
            $iv = random_bytes(16);
            return $iv . openssl_encrypt($data, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);
        }
        return self::rc4($key, $data);
    }

    private function setupEncryption(string $mode, string $owner, string $user): int
    {
        $p = -1068; // print + copy allowed, typical
        $this->cipher = $mode;
        if ($mode === 'aes256') {
            $this->fileKey = random_bytes(32);
            [$uvs, $uks, $ovs, $oks] = [random_bytes(8), random_bytes(8), random_bytes(8), random_bytes(8)];
            $u = self::hash6($user, $uvs, '') . $uvs . $uks;
            $ue = openssl_encrypt($this->fileKey, 'aes-256-cbc', self::hash6($user, $uks, ''), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
            $o = self::hash6($owner, $ovs, $u) . $ovs . $oks;
            $oe = openssl_encrypt($this->fileKey, 'aes-256-cbc', self::hash6($owner, $oks, $u), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
            $perms = openssl_encrypt(pack('V', $p) . "\xFF\xFF\xFF\xFFTadb" . random_bytes(4), 'aes-256-ecb', $this->fileKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            $dict = '<< /Filter /Standard /V 5 /R 6 /Length 256 /P ' . $p . ' /O <' . bin2hex($o) . '> /U <' . bin2hex($u) . '> /OE <' . bin2hex((string) $oe) . '> /UE <' . bin2hex((string) $ue) . '> /Perms <' . bin2hex((string) $perms) . '>'
                . ' /CF << /StdCF << /CFM /AESV3 /AuthEvent /DocOpen /Length 32 >> >> /StmF /StdCF /StrF /StdCF >>';
            return $this->encNum = $this->add($dict);
        }
        $r = $mode === 'aes128' ? 4 : 3;
        $n = 16;
        // Algorithm 3: /O
        $h = md5(substr($owner . self::PAD, 0, 32), true);
        for ($i = 0; $i < 50; $i++) {
            $h = md5($h, true);
        }
        $o = self::rc4($h, substr($user . self::PAD, 0, 32));
        for ($i = 1; $i <= 19; $i++) {
            $o = self::rc4($h ^ str_repeat(chr($i), 16), $o);
        }
        // Algorithm 2: file key
        $k = md5(substr($user . self::PAD, 0, 32) . $o . pack('V', $p & 0xFFFFFFFF) . $this->id, true);
        for ($i = 0; $i < 50; $i++) {
            $k = md5(substr($k, 0, $n), true);
        }
        $this->fileKey = substr($k, 0, $n);
        // Algorithm 5: /U
        $u = self::rc4($this->fileKey, md5(self::PAD . $this->id, true));
        for ($i = 1; $i <= 19; $i++) {
            $u = self::rc4($this->fileKey ^ str_repeat(chr($i), $n), $u);
        }
        $u .= str_repeat("\0", 16);
        $cf = $mode === 'aes128' ? ' /CF << /StdCF << /CFM /AESV2 /AuthEvent /DocOpen /Length 16 >> >> /StmF /StdCF /StrF /StdCF' : '';
        $dict = '<< /Filter /Standard /V ' . ($r === 4 ? 4 : 2) . ' /R ' . $r . ' /Length 128 /P ' . $p . ' /O <' . bin2hex($o) . '> /U <' . bin2hex($u) . '>' . $cf . ' >>';
        return $this->encNum = $this->add($dict);
    }

    private static function hash6(string $pw, string $salt, string $udata): string
    {
        $k = hash('sha256', $pw . $salt . $udata, true);
        $i = 0;
        while (true) {
            $k1 = str_repeat($pw . $k . $udata, 64);
            $e = (string) openssl_encrypt($k1, 'aes-128-cbc', substr($k, 0, 16), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($k, 16, 16));
            $mod = array_sum(array_map('ord', str_split(substr($e, 0, 16)))) % 3;
            $k = hash(['sha256', 'sha384', 'sha512'][$mod], $e, true);
            $i++;
            if ($i >= 64 && ord($e[strlen($e) - 1]) <= $i - 32) {
                return substr($k, 0, 32);
            }
        }
    }

    public static function rc4(string $key, string $data): string
    {
        $s = range(0, 255);
        $j = 0;
        $kl = strlen($key);
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % $kl])) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $i = $j = 0;
        $out = '';
        for ($c = 0, $len = strlen($data); $c < $len; $c++) {
            $i = ($i + 1) % 256;
            $j = ($j + $s[$i]) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
            $out .= $data[$c] ^ chr($s[($s[$i] + $s[$j]) % 256]);
        }
        return $out;
    }

    /** LZW encoder (EarlyChange 1) for filter tests. */
    public static function lzw(string $data): string
    {
        $dict = [];
        for ($i = 0; $i < 256; $i++) {
            $dict[chr($i)] = $i;
        }
        $next = 258;
        $width = 9;
        $bits = '';
        $emit = static function (int $code) use (&$bits, &$width): void {
            $bits .= str_pad(decbin($code), $width, '0', STR_PAD_LEFT);
        };
        $emit(256);
        $w = '';
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $c = $data[$i];
            if (isset($dict[$w . $c])) {
                $w .= $c;
                continue;
            }
            $emit($dict[$w]);
            $dict[$w . $c] = $next++;
            if ($next + 1 > (1 << $width) && $width < 12) {
                $width++;
            }
            if ($next >= 4094) {
                $emit($dict[$c]);
                $emit(256);
                $dict = array_slice($dict, 0, 256, true);
                $next = 258;
                $width = 9;
                $w = '';
                continue;
            }
            $w = $c;
        }
        if ($w !== '') {
            $emit($dict[$w]);
        }
        $emit(257);
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            $out .= chr((int) bindec($byte));
        }
        return $out;
    }

    public static function ascii85(string $data): string
    {
        $out = '';
        foreach (str_split($data, 4) as $chunk) {
            $n = strlen($chunk);
            $v = unpack('N', str_pad($chunk, 4, "\0"))[1];
            if ($v === 0 && $n === 4) {
                $out .= 'z';
                continue;
            }
            $enc = '';
            for ($i = 0; $i < 5; $i++) {
                $enc = chr($v % 85 + 33) . $enc;
                $v = intdiv($v, 85);
            }
            $out .= substr($enc, 0, $n + 1);
        }
        return $out . '~>';
    }
}
