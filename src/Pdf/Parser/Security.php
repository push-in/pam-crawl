<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Standard security handler (ISO 32000-2 §7.6.4): RC4 40–128 bit (R2–R4),
 * AES-128 (AESV2, R4) and AES-256 (AESV3, R5 and R6). Opens with the user password
 * (empty by default — the common "owner-password-only" PDFs) or the owner password.
 */
final class Security
{
    private const string PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    private string $key = '';
    /** 'none' | 'rc4' | 'aes128' | 'aes256' */
    private string $stmMethod = 'rc4';
    private string $strMethod = 'rc4';
    public readonly bool $encryptMetadata;
    public readonly string $description;

    private function __construct(private readonly int $v, private readonly int $r, private readonly int $length, bool $encryptMetadata)
    {
        $this->encryptMetadata = $encryptMetadata;
        $this->description = 'Standard V' . $v . ' R' . $r;
    }

    /** @param \Closure(mixed): mixed $resolve */
    public static function open(Dict $enc, string $id0, string $password, \Closure $resolve): self
    {
        $filter = $resolve($enc->get('Filter'));
        if (!$filter instanceof Name || $filter->name !== 'Standard') {
            throw new PdfException('unsupported security handler ' . ($filter instanceof Name ? $filter->name : '?'));
        }
        $int = static fn (string $k, int $d): int => is_numeric($v = $resolve($enc->get($k))) ? (int) $v : $d;
        $str = static fn (string $k): string => is_string($v = $resolve($enc->get($k))) ? $v : '';
        $v = $int('V', 0);
        $r = $int('R', 2);
        $meta = $resolve($enc->get('EncryptMetadata'));
        $self = new self($v, $r, $int('Length', 40), $meta !== false);
        if ($v === 4 || $v === 5) {
            $cf = $resolve($enc->get('CF'));
            $method = static function (string $which) use ($enc, $cf, $resolve): string {
                $name = $resolve($enc->get($which));
                $name = $name instanceof Name ? $name->name : 'Identity';
                if ($name === 'Identity') {
                    return 'none';
                }
                $filter = $cf instanceof Dict ? $resolve($cf->get($name)) : null;
                $cfm = $filter instanceof Dict ? $resolve($filter->get('CFM')) : null;
                return match ($cfm instanceof Name ? $cfm->name : 'None') {
                    'V2' => 'rc4', 'AESV2' => 'aes128', 'AESV3' => 'aes256', default => 'none',
                };
            };
            $self->stmMethod = $method('StmF');
            $self->strMethod = $method('StrF');
        } elseif ($v !== 1 && $v !== 2) {
            throw new PdfException('unsupported encryption V' . $v);
        }
        $o = $str('O');
        $u = $str('U');
        $p = $int('P', 0);
        if ($r >= 5) {
            $self->key = $self->keyR6($password, $o, $u, $str('OE'), $str('UE'))
                ?? throw new PdfException('encrypted PDF: password required (AES-256 R' . $r . ')');
        } else {
            $self->key = $self->keyR4($password, $o, $u, $p, $id0)
                ?? throw new PdfException('encrypted PDF: password required (R' . $r . ')');
        }
        return $self;
    }

    public function decryptString(string $data, int $num, int $gen): string
    {
        return $this->decrypt($data, $num, $gen, $this->strMethod);
    }

    public function decryptStream(string $data, int $num, int $gen): string
    {
        return $this->decrypt($data, $num, $gen, $this->stmMethod);
    }

    private function decrypt(string $data, int $num, int $gen, string $method): string
    {
        if ($method === 'none' || $data === '') {
            return $data;
        }
        if ($method === 'aes256') {
            return self::aes($data, $this->key, 'aes-256-cbc');
        }
        $n = strlen($this->key);
        $extra = substr(pack('V', $num), 0, 3) . substr(pack('V', $gen), 0, 2) . ($method === 'aes128' ? 'sAlT' : '');
        $key = substr(md5($this->key . $extra, true), 0, min($n + 5, 16));
        return $method === 'aes128' ? self::aes($data, $key, 'aes-128-cbc') : self::rc4($key, $data);
    }

    private static function aes(string $data, string $key, string $cipher): string
    {
        if (strlen($data) < 32) {
            return '';
        }
        $iv = substr($data, 0, 16);
        $body = substr($data, 16);
        $body = substr($body, 0, strlen($body) - strlen($body) % 16);
        $out = openssl_decrypt($body, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($out === false || $out === '') {
            return '';
        }
        $pad = ord($out[strlen($out) - 1]);
        return $pad >= 1 && $pad <= 16 && substr($out, -$pad) === str_repeat(chr($pad), $pad) ? substr($out, 0, -$pad) : $out;
    }

    public static function rc4(string $key, string $data): string
    {
        static $native = null;
        if ($native === null) {
            $probe = @openssl_encrypt('Plaintext', 'rc4', 'Key', OPENSSL_RAW_DATA);
            $native = $probe === hex2bin('bbf316e8d940af0ad3');
        }
        if ($native) {
            $out = @openssl_encrypt($data, 'rc4', $key, OPENSSL_RAW_DATA);
            if (is_string($out)) {
                return $out;
            }
        }
        $s = range(0, 255);
        $kl = strlen($key);
        if ($kl === 0) {
            return $data;
        }
        $j = 0;
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % $kl])) & 0xFF;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $i = $j = 0;
        $len = strlen($data);
        $out = '';
        for ($k = 0; $k < $len; $k++) {
            $i = ($i + 1) & 0xFF;
            $j = ($j + $s[$i]) & 0xFF;
            $t = $s[$i];
            $s[$i] = $s[$j];
            $s[$j] = $t;
            $out .= chr(ord($data[$k]) ^ $s[($s[$i] + $t) & 0xFF]);
        }
        return $out;
    }

    /** Algorithms 2, 4/5 (user) and 7 (owner) for R2–R4; returns the file key. */
    private function keyR4(string $password, string $o, string $u, int $p, string $id0): ?string
    {
        $n = $this->r === 2 ? 5 : max(5, min(16, intdiv($this->length, 8)));
        $o = substr($o, 0, 32);
        $tryUser = function (string $pw) use ($n, $o, $u, $p, $id0): ?string {
            $h = md5(substr($pw . self::PAD, 0, 32) . $o . pack('V', $p & 0xFFFFFFFF) . $id0 . ($this->r >= 4 && !$this->encryptMetadata ? "\xFF\xFF\xFF\xFF" : ''), true);
            if ($this->r >= 3) {
                for ($i = 0; $i < 50; $i++) {
                    $h = md5(substr($h, 0, $n), true);
                }
            }
            $key = substr($h, 0, $n);
            if ($this->r === 2) {
                return self::rc4($key, self::PAD) === substr($u, 0, 32) ? $key : null;
            }
            $x = self::rc4($key, md5(self::PAD . $id0, true));
            for ($i = 1; $i <= 19; $i++) {
                $x = self::rc4($key ^ str_repeat(chr($i), $n), $x);
            }
            return substr($x, 0, 16) === substr($u, 0, 16) ? $key : null;
        };
        $key = $tryUser($password);
        if ($key !== null) {
            return $key;
        }
        // treat the password as the owner password: recover the user password from /O
        $h = md5(substr($password . self::PAD, 0, 32), true);
        if ($this->r >= 3) {
            for ($i = 0; $i < 50; $i++) {
                $h = md5($h, true);
            }
        }
        $okey = substr($h, 0, $n);
        if ($this->r === 2) {
            $user = self::rc4($okey, $o);
        } else {
            $user = $o;
            for ($i = 19; $i >= 0; $i--) {
                $user = self::rc4($okey ^ str_repeat(chr($i), $n), $user);
            }
        }
        return $tryUser($user);
    }

    /** Algorithms 2.A / 2.B (R5, R6). */
    private function keyR6(string $password, string $o, string $u, string $oe, string $ue): ?string
    {
        $password = substr($password, 0, 127);
        if (strlen($u) < 48 || strlen($o) < 48) {
            return null;
        }
        $u48 = substr($u, 0, 48);
        $zeroIv = str_repeat("\0", 16);
        if ($this->hash($password, substr($u, 32, 8), '') === substr($u, 0, 32)) {
            $ik = $this->hash($password, substr($u, 40, 8), '');
            $key = openssl_decrypt(substr($ue, 0, 32), 'aes-256-cbc', $ik, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $zeroIv);
            return is_string($key) && strlen($key) === 32 ? $key : null;
        }
        if ($this->hash($password, substr($o, 32, 8), $u48) === substr($o, 0, 32)) {
            $ik = $this->hash($password, substr($o, 40, 8), $u48);
            $key = openssl_decrypt(substr($oe, 0, 32), 'aes-256-cbc', $ik, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $zeroIv);
            return is_string($key) && strlen($key) === 32 ? $key : null;
        }
        return null;
    }

    private function hash(string $password, string $salt, string $udata): string
    {
        $k = hash('sha256', $password . $salt . $udata, true);
        if ($this->r === 5) {
            return $k;
        }
        for ($i = 1; ; $i++) {
            $k1 = str_repeat($password . $k . $udata, 64);
            $e = (string) openssl_encrypt($k1, 'aes-128-cbc', substr($k, 0, 16), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($k, 16, 16));
            $sum = 0;
            for ($j = 0; $j < 16; $j++) {
                $sum += ord($e[$j]);
            }
            $k = hash(['sha256', 'sha384', 'sha512'][$sum % 3], $e, true);
            if ($i >= 64 && ord($e[strlen($e) - 1]) <= $i - 32) {
                break;
            }
            if ($i > 2000) {
                break;
            }
        }
        return substr($k, 0, 32);
    }
}
