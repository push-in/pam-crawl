<?php

declare(strict_types=1);

namespace Pam\Crawl\Export;

/** Write extracted DTOs/arrays to CSV (header from the first row's keys). */
final class Csv
{
    /** @param iterable<object|array<string, mixed>> $rows */
    public static function write(string $path, iterable $rows): int
    {
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$path}");
        }
        $header = null;
        $count = 0;
        foreach ($rows as $row) {
            $data = is_object($row) ? get_object_vars($row) : $row;
            $data = array_map(static fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $data);
            if ($header === null) {
                $header = array_keys($data);
                fputcsv($handle, $header, ',', '"', '');
            }
            fputcsv($handle, array_map(static fn ($k) => $data[$k] ?? '', $header), ',', '"', '');
            ++$count;
        }
        fclose($handle);
        return $count;
    }
}
