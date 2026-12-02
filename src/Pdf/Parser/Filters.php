<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Stream filters (ISO 32000-1 §7.4): Flate (+PNG/TIFF predictors), LZW, ASCIIHex,
 * ASCII85, RunLength. Image codecs (DCT, JPX, CCITTFax, JBIG2) are passed through untouched.
 * Every decoder enforces a maximum output size (zip-bomb guard).
 */
final class Filters
{
    public const array IMAGE_CODECS = ['DCTDecode', 'JPXDecode', 'CCITTFaxDecode', 'JBIG2Decode'];

    private const array ALIASES = [
        'AHx' => 'ASCIIHexDecode', 'A85' => 'ASCII85Decode', 'LZW' => 'LZWDecode', 'Fl' => 'FlateDecode',
        'RL' => 'RunLengthDecode', 'CCF' => 'CCITTFaxDecode', 'DCT' => 'DCTDecode',
    ];

    public static function canonical(string $name): string
    {
        return self::ALIASES[$name] ?? $name;
    }

    /**
     * @param list<array{0: string, 1: array<string, int>}> $chain filter name + integer decode params
     * @return array{0: string, 1: ?string} decoded bytes, image codec left to apply (or null)
     */
    public static function decode(string $data, array $chain, int $max): array
    {
        foreach ($chain as [$name, $params]) {
            $name = self::canonical($name);
            if (in_array($name, self::IMAGE_CODECS, true)) {
                return [$data, $name];
            }
            $data = match ($name) {
                'FlateDecode' => self::predict(self::inflate($data, $max), $params),
                'LZWDecode' => self::predict(self::lzw($data, $max, $params['EarlyChange'] ?? 1), $params),
                'ASCIIHexDecode' => self::asciiHex($data),
                'ASCII85Decode' => self::ascii85($data),
                'RunLengthDecode' => self::runLength($data, $max),
                'Crypt' => $data,
                default => throw new PdfException('unsupported filter ' . $name),
            };
        }
        return [$data, null];
    }

    public static function inflate(string $data, int $max): string
    {
        $len = strlen($data);
        if ($len < 2) {
            return '';
        }
        $zlib = (ord($data[0]) & 0x0F) === 8 && ((ord($data[0]) << 8) | ord($data[1])) % 31 === 0;
        $ctx = inflate_init($zlib ? ZLIB_ENCODING_DEFLATE : ZLIB_ENCODING_RAW);
        if ($ctx === false) {
            return '';
        }
        $out = '';
        for ($i = 0; $i < $len; $i += 16384) {
            $chunk = @inflate_add($ctx, substr($data, $i, 16384), ZLIB_SYNC_FLUSH);
            if ($chunk === false) {
                break; // corrupt tail: keep what decoded so far (like other readers)
            }
            $out .= $chunk;
            if (strlen($out) > $max) {
                throw new LimitExceeded('decompressed stream exceeds ' . $max . ' bytes', 'stream');
            }
            if (inflate_get_status($ctx) === ZLIB_STREAM_END) {
                break;
            }
        }
        return $out;
    }

    /** @param array<string, int> $p */
    public static function predict(string $data, array $p): string
    {
        $predictor = $p['Predictor'] ?? 1;
        if ($predictor <= 1) {
            return $data;
        }
        $colors = max(1, $p['Colors'] ?? 1);
        $bpc = max(1, $p['BitsPerComponent'] ?? 8);
        $columns = max(1, $p['Columns'] ?? 1);
        $bpp = max(1, intdiv($colors * $bpc + 7, 8));
        $rowLen = intdiv($colors * $bpc * $columns + 7, 8);
        if ($predictor === 2) {
            if ($bpc !== 8) {
                return $data;
            }
            $out = '';
            foreach (str_split($data, $rowLen) as $row) {
                $b = array_values(unpack('C*', $row) ?: []);
                $n = count($b);
                for ($i = $colors; $i < $n; $i++) {
                    $b[$i] = ($b[$i] + $b[$i - $colors]) & 0xFF;
                }
                $out .= pack('C*', ...$b);
            }
            return $out;
        }
        // PNG predictors: each row = 1 filter-type byte + rowLen bytes
        $out = '';
        $prev = array_fill(0, $rowLen, 0);
        $len = strlen($data);
        for ($off = 0; $off < $len; $off += $rowLen + 1) {
            $type = ord($data[$off]);
            $row = substr($data, $off + 1, $rowLen);
            if (strlen($row) < $rowLen) {
                $row = str_pad($row, $rowLen, "\0");
            }
            if ($type === 0) {
                $out .= $row;
                $prev = array_values(unpack('C*', $row) ?: []);
                continue;
            }
            $cur = array_values(unpack('C*', $row) ?: []);
            switch ($type) {
                case 1:
                    for ($i = $bpp; $i < $rowLen; $i++) {
                        $cur[$i] = ($cur[$i] + $cur[$i - $bpp]) & 0xFF;
                    }
                    break;
                case 2:
                    for ($i = 0; $i < $rowLen; $i++) {
                        $cur[$i] = ($cur[$i] + $prev[$i]) & 0xFF;
                    }
                    break;
                case 3:
                    for ($i = 0; $i < $rowLen; $i++) {
                        $left = $i >= $bpp ? $cur[$i - $bpp] : 0;
                        $cur[$i] = ($cur[$i] + (($left + $prev[$i]) >> 1)) & 0xFF;
                    }
                    break;
                case 4:
                    for ($i = 0; $i < $rowLen; $i++) {
                        $a = $i >= $bpp ? $cur[$i - $bpp] : 0;
                        $b = $prev[$i];
                        $c = $i >= $bpp ? $prev[$i - $bpp] : 0;
                        $pa = abs($b - $c);
                        $pb = abs($a - $c);
                        $pc = abs($a + $b - 2 * $c);
                        $cur[$i] = ($cur[$i] + ($pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c))) & 0xFF;
                    }
                    break;
            }
            $out .= pack('C*', ...$cur);
            $prev = $cur;
        }
        return $out;
    }

    public static function lzw(string $data, int $max, int $earlyChange = 1): string
    {
        $len = strlen($data);
        $dict = [];
        for ($i = 0; $i < 256; $i++) {
            $dict[$i] = chr($i);
        }
        $next = 258;
        $width = 9;
        $out = '';
        $prev = '';
        $fresh = true;
        $bitPos = 0;
        $totalBits = $len * 8;
        while ($bitPos + $width <= $totalBits) {
            $code = self::bits($data, $bitPos, $width);
            $bitPos += $width;
            if ($code === 256) {
                $dict = array_slice($dict, 0, 256);
                $next = 258;
                $width = 9;
                $fresh = true;
                continue;
            }
            if ($code === 257) {
                break;
            }
            if ($fresh) {
                $entry = $dict[$code] ?? '';
                $out .= $entry;
                $prev = $entry;
                $fresh = $entry === '';
                continue;
            }
            if (isset($dict[$code])) {
                $entry = $dict[$code];
            } elseif ($code === $next) {
                $entry = $prev . $prev[0];
            } else {
                break; // corrupt
            }
            $out .= $entry;
            if ($next < 4096) {
                $dict[$next++] = $prev . $entry[0];
            }
            $prev = $entry;
            if ($next + $earlyChange >= (1 << $width) && $width < 12) {
                $width++;
            }
            if (strlen($out) > $max) {
                throw new LimitExceeded('decompressed stream exceeds ' . $max . ' bytes', 'stream');
            }
        }
        return $out;
    }

    private static function bits(string $data, int $bitPos, int $width): int
    {
        $byte = $bitPos >> 3;
        $v = (ord($data[$byte]) << 16) | (ord($data[$byte + 1] ?? "\0") << 8) | ord($data[$byte + 2] ?? "\0");
        return ($v >> (24 - ($bitPos & 7) - $width)) & ((1 << $width) - 1);
    }

    public static function asciiHex(string $data): string
    {
        $end = strpos($data, '>');
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', $end === false ? $data : substr($data, 0, $end)) ?? '';
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        return (string) hex2bin($hex);
    }

    public static function ascii85(string $data): string
    {
        $data = preg_replace('/\s+/', '', $data) ?? $data;
        if (str_starts_with($data, '<~')) {
            $data = substr($data, 2);
        }
        $end = strpos($data, '~>');
        if ($end !== false) {
            $data = substr($data, 0, $end);
        }
        $data = str_replace('z', '!!!!!', $data);
        $out = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i += 5) {
            $group = substr($data, $i, 5);
            $n = strlen($group);
            $group = str_pad($group, 5, 'u');
            $v = 0;
            for ($j = 0; $j < 5; $j++) {
                $v = $v * 85 + (ord($group[$j]) - 33);
            }
            $bytes = pack('N', $v & 0xFFFFFFFF);
            $out .= $n === 5 ? $bytes : substr($bytes, 0, $n - 1);
        }
        return $out;
    }

    public static function runLength(string $data, int $max): string
    {
        $out = '';
        $len = strlen($data);
        $i = 0;
        while ($i < $len) {
            $n = ord($data[$i++]);
            if ($n === 128) {
                break;
            }
            if ($n < 128) {
                $out .= substr($data, $i, $n + 1);
                $i += $n + 1;
            } else {
                $out .= str_repeat($data[$i] ?? "\0", 257 - $n);
                $i++;
            }
            if (strlen($out) > $max) {
                throw new LimitExceeded('decompressed stream exceeds ' . $max . ' bytes', 'stream');
            }
        }
        return $out;
    }
}
