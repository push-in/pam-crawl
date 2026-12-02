<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Locale-tolerant number parsing ("1.234,5", "1,234.5", "12k"). */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Number implements Transform
{
    public function apply(mixed $value, Context $ctx): mixed
    {
        return is_int($value) || is_float($value) || $value === null ? $value : self::parse((is_scalar($value) || $value instanceof \Stringable ? (string) $value : ''));
    }

    public static function parse(string $text): ?float
    {
        if (!preg_match('/-?\d[\d.,\s\x{00A0}\x{202F}]*(?:[kKmM](?![a-zA-Z]))?/u', $text, $m)) {
            return null;
        }
        $raw = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $m[0]) ?? $m[0];
        $multiplier = 1;
        if (preg_match('/[kK]$/', $raw)) {
            $multiplier = 1000;
        } elseif (preg_match('/[mM]$/', $raw)) {
            $multiplier = 1_000_000;
        }
        $raw = rtrim($raw, 'kKmM.,');
        $dots = substr_count($raw, '.');
        $commas = substr_count($raw, ',');
        if ($dots > 0 && $commas > 0) {
            $decimal = strrpos($raw, '.') > strrpos($raw, ',') ? '.' : ',';
        } elseif ($commas > 0) {
            $decimal = $commas === 1 && !preg_match('/,\d{3}$/', $raw) ? ',' : null;
        } elseif ($dots > 0) {
            $decimal = $dots === 1 && !preg_match('/^-?\d{1,3}\.\d{3}$/', $raw) ? '.' : null;
        } else {
            $decimal = null;
        }
        if ($decimal === null) {
            $normalized = str_replace([',', '.'], '', $raw);
        } else {
            $normalized = str_replace($decimal === '.' ? ',' : '.', '', $raw);
            $normalized = str_replace(',', '.', $normalized);
        }
        return is_numeric($normalized) ? (float) $normalized * $multiplier : null;
    }
}
