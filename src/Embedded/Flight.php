<?php

declare(strict_types=1);

namespace Pam\Crawl\Embedded;

/**
 * Parses React Server Components "flight" rows (Next.js app router):
 * `id:JSON`, `id:I[...]` (client modules) and `id:T<hexlen>,<text>` (large text chunks).
 */
final class Flight
{
    /** @return array{rows: array<string, mixed>, text: list<string>} */
    public static function parse(string $payload): array
    {
        $rows = [];
        $texts = [];
        $offset = 0;
        $length = strlen($payload);
        while ($offset < $length && count($rows) < 50_000) {
            if (!preg_match('/\G([0-9a-f]+):([A-Z]?)/A', $payload, $m, 0, $offset)) {
                $next = strpos($payload, "\n", $offset);
                if ($next === false) {
                    break;
                }
                $offset = $next + 1;
                continue;
            }
            $offset += strlen($m[0]);
            if ($m[2] === 'T' && preg_match('/\G([0-9a-f]+),/A', $payload, $t, 0, $offset)) {
                $size = (int) hexdec($t[1]);
                $offset += strlen($t[0]);
                $texts[] = substr($payload, $offset, $size);
                $offset += $size;
                continue;
            }
            $end = strpos($payload, "\n", $offset);
            $end = $end === false ? $length : $end;
            $json = substr($payload, $offset, $end - $offset);
            $offset = $end + 1;
            if ($m[2] === 'I' || $m[2] === 'HL') {
                continue;
            }
            $decoded = json_decode($json, true);
            if ($decoded !== null) {
                $rows[$m[1]] = $decoded;
            }
        }
        return ['rows' => $rows, 'text' => $texts];
    }

    /**
     * All human-readable strings reachable from React element trees, in order.
     *
     * @return list<string>
     */
    public static function strings(mixed $node, int $min = 2): array
    {
        $out = [];
        $walk = static function (mixed $n) use (&$walk, &$out, $min): void {
            if (is_string($n)) {
                if (mb_strlen($n) >= $min && !str_starts_with($n, '$') && !preg_match('#^(/|https?:|[\w-]+\.(js|css))#', $n) && preg_match('/\p{L}/u', $n)) {
                    $out[] = $n;
                }
                return;
            }
            if (is_array($n)) {
                foreach ($n as $key => $v) {
                    if (in_array($key, ['className', 'href', 'src', 'style', 'id', 'type', 'rel', 'key'], true)) {
                        continue;
                    }
                    $walk($v);
                }
            }
        };
        $walk($node);
        return $out;
    }
}
