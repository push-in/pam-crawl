<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal Image XObject → file bytes without external tools: DCT as JPEG and JPX as JPEG 2000
 * (passthrough), CCITT G3/G4 wrapped in a TIFF header, raw samples (Gray/RGB/CMYK/Indexed/
 * ICCBased/ImageMask, 1–16 bpc, /Decode inversion) encoded as PNG with zlib. Optional JPEG
 * re-encoding via GD when a quality is given.
 */
final class ImageWriter
{
    public const int MAX_PIXELS = 40_000_000;

    /** @return array{width: int, height: int, bits_per_component: int, color_space: string, filter: string} */
    public static function info(Document $doc, Stream $img): array
    {
        $d = $img->dict;
        $mask = $doc->resolve($d->get('ImageMask')) === true;
        $cs = $doc->resolve($d->get('ColorSpace') ?? $d->get('CS'));
        $csName = $mask ? 'ImageMask' : ($cs instanceof Name ? $cs->name : (is_array($cs) && ($cs[0] ?? null) instanceof Name ? $cs[0]->name : 'DeviceRGB'));
        $chain = $doc->filterChain($d);
        $last = $chain === [] ? '' : Filters::canonical($chain[count($chain) - 1][0]);
        return [
            'width' => $doc->intOf($d->get('Width') ?? $d->get('W')),
            'height' => $doc->intOf($d->get('Height') ?? $d->get('H')),
            'bits_per_component' => $mask ? 1 : $doc->intOf($d->get('BitsPerComponent') ?? $d->get('BPC'), 8),
            'color_space' => $csName,
            'filter' => $last,
        ];
    }

    /** @return array{0: string, 1: string}|null [extension, bytes] */
    public static function encode(Document $doc, Stream $img, int $jpegQuality = 0): ?array
    {
        $info = self::info($doc, $img);
        [$w, $h, $bpc] = [$info['width'], $info['height'], $info['bits_per_component']];
        if ($w <= 0 || $h <= 0 || $w * $h > self::MAX_PIXELS) {
            return null;
        }
        [$data, $codec] = $doc->decodeImage($img);
        if ($codec === 'DCTDecode') {
            return ['jpg', $data];
        }
        if ($codec === 'JPXDecode') {
            return ['jp2', $data];
        }
        if ($codec === 'JBIG2Decode') {
            return ['jb2', $data];
        }
        if ($codec === 'CCITTFaxDecode') {
            $chain = $doc->filterChain($img->dict);
            $k = $chain[count($chain) - 1][1]['K'] ?? 0;
            return ['tif', self::tiff($data, $w, $h, $k)];
        }
        $d = $img->dict;
        $mask = $info['color_space'] === 'ImageMask';
        [$kind, $comps, $palette] = $mask ? ['gray', 1, ''] : self::colorSpace($doc, $doc->resolve($d->get('ColorSpace') ?? $d->get('CS')), 0);
        if (!in_array($bpc, [1, 2, 4, 8, 16], true) || ($kind !== 'gray' && $kind !== 'indexed' && $bpc < 8)) {
            return null;
        }
        $rowBytes = intdiv($w * $comps * $bpc + 7, 8);
        $need = $rowBytes * $h;
        $data = strlen($data) < $need ? str_pad($data, $need, "\0") : substr($data, 0, $need);
        $decode = $doc->numbers($d->get('Decode') ?? $d->get('D'));
        if (($kind === 'gray' || $kind === 'cmyk') && count($decode) >= 2 && $decode[0] > $decode[1]) {
            $data = ~$data;
        }
        if ($kind === 'cmyk') {
            if ($bpc !== 8) {
                return null;
            }
            $data = self::cmykToRgb($data);
            [$kind, $comps] = ['rgb', 3];
            $rowBytes = $w * 3;
        }
        if ($kind === 'indexed' && $bpc > 8) {
            return null;
        }
        $png = self::png($data, $w, $h, $bpc, match ($kind) { 'rgb' => 2, 'indexed' => 3, default => 0 }, $rowBytes, $palette);
        if ($jpegQuality > 0 && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $im = @imagecreatefromstring($png);
            if ($im !== false) {
                ob_start();
                imagejpeg($im, null, max(1, min(100, $jpegQuality)));
                $jpg = (string) ob_get_clean();
                if ($jpg !== '') {
                    return ['jpg', $jpg];
                }
            }
        }
        return ['png', $png];
    }

    /**
     * @return array{0: string, 1: int, 2: string} kind (gray|rgb|cmyk|indexed|unknown), components, RGB palette
     */
    private static function colorSpace(Document $doc, mixed $cs, int $depth): array
    {
        $cs = $doc->resolve($cs);
        $name = $cs instanceof Name ? $cs->name : (is_array($cs) && ($cs[0] ?? null) instanceof Name ? $cs[0]->name : 'DeviceRGB');
        switch ($name) {
            case 'DeviceGray': case 'CalGray': case 'G':
                return ['gray', 1, ''];
            case 'DeviceRGB': case 'CalRGB': case 'RGB': case 'Lab':
                return ['rgb', 3, ''];
            case 'DeviceCMYK': case 'CMYK':
                return ['cmyk', 4, ''];
            case 'ICCBased':
                $n = $doc->intOf($doc->dictOf(is_array($cs) ? ($cs[1] ?? null) : null)?->get('N'), 3);
                return $n === 1 ? ['gray', 1, ''] : ($n === 4 ? ['cmyk', 4, ''] : ['rgb', 3, '']);
            case 'Separation': case 'DeviceN':
                $n = $name === 'DeviceN' ? count($doc->listOf(is_array($cs) ? ($cs[1] ?? null) : null)) : 1;
                return $n === 1 ? ['gray', 1, ''] : ['unknown', max(1, $n), ''];
            case 'Indexed': case 'I':
                if (!is_array($cs) || $depth > 2) {
                    return ['unknown', 1, ''];
                }
                [$baseKind, $baseComps] = self::colorSpace($doc, $cs[1] ?? null, $depth + 1);
                $hival = $doc->intOf($cs[2] ?? null);
                $lookup = $doc->resolve($cs[3] ?? null);
                $table = $lookup instanceof Stream ? $doc->safeDecode($lookup) : (is_string($lookup) ? $lookup : '');
                $table = substr(str_pad($table, ($hival + 1) * $baseComps, "\0"), 0, ($hival + 1) * $baseComps);
                $palette = match ($baseKind) {
                    'gray' => implode('', array_map(static fn (string $g): string => str_repeat($g, 3), str_split($table))),
                    'cmyk' => self::cmykToRgb($table),
                    default => $baseComps === 3 ? $table : '',
                };
                return $palette === '' ? ['unknown', 1, ''] : ['indexed', 1, $palette];
        }
        return ['rgb', 3, ''];
    }

    private static function cmykToRgb(string $data): string
    {
        $out = '';
        $n = strlen($data);
        for ($i = 0; $i + 3 < $n; $i += 4) {
            $k = ord($data[$i + 3]);
            $out .= chr(max(0, 255 - ord($data[$i]) - $k)) . chr(max(0, 255 - ord($data[$i + 1]) - $k)) . chr(max(0, 255 - ord($data[$i + 2]) - $k));
        }
        return $out;
    }

    public static function png(string $data, int $w, int $h, int $depth, int $colorType, int $rowBytes, string $palette = ''): string
    {
        $raw = '';
        for ($y = 0; $y < $h; $y++) {
            $raw .= "\0" . substr($data, $y * $rowBytes, $rowBytes);
        }
        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $w, $h, $depth, $colorType, 0, 0, 0))
            . ($colorType === 3 ? $chunk('PLTE', substr($palette, 0, 768)) : '')
            . $chunk('IDAT', (string) gzcompress($raw, 6))
            . $chunk('IEND', '');
    }

    /** Wrap raw CCITT G3/G4 data in a minimal little-endian TIFF. */
    private static function tiff(string $data, int $w, int $h, int $k): string
    {
        $tags = [
            [256, 4, $w], [257, 4, $h], [258, 3, 1], [259, 3, $k < 0 ? 4 : 3], [262, 3, 0],
            [273, 4, 0], [277, 3, 1], [278, 4, $h], [279, 4, strlen($data)], [292, 4, $k > 0 ? 1 : 0],
        ];
        $ifdSize = 2 + count($tags) * 12 + 4;
        $dataOffset = 8 + $ifdSize;
        $ifd = pack('v', count($tags));
        foreach ($tags as [$tag, $type, $value]) {
            if ($tag === 273) {
                $value = $dataOffset;
            }
            $ifd .= pack('vvV', $tag, $type, 1) . ($type === 3 ? pack('vv', $value, 0) : pack('V', $value));
        }
        return "II*\0" . pack('V', 8) . $ifd . pack('V', 0) . $data;
    }
}
