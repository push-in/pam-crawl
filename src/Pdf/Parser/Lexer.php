<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/**
 * @internal PDF object tokenizer/parser (ISO 32000-1 §7.2–7.3).
 * Values: null|bool|int|float|string (raw bytes)|Name|Ref|Dict|list<mixed>|Keyword.
 */
final class Lexer
{
    public const string WS = "\0\t\n\f\r ";
    public const string WS_DELIM = "\0\t\n\f\r ()<>[]{}/%";

    public int $pos;
    public readonly int $len;

    public function __construct(public readonly string $s, int $pos = 0)
    {
        $this->pos = $pos;
        $this->len = strlen($s);
    }

    public function skipWs(): void
    {
        $s = $this->s;
        while ($this->pos < $this->len) {
            $this->pos += strspn($s, self::WS, $this->pos);
            if ($this->pos < $this->len && $s[$this->pos] === '%') {
                $this->pos += strcspn($s, "\r\n", $this->pos);
                continue;
            }
            return;
        }
    }

    public function atEnd(): bool
    {
        $this->skipWs();
        return $this->pos >= $this->len;
    }

    /**
     * Next object, or a Keyword for bare words (obj, endobj, stream, R handled, operators...).
     * Returns null at end of input as well as for the `null` keyword — check atEnd() first.
     */
    public function value(bool $refs = true, int $depth = 0): mixed
    {
        $this->skipWs();
        if ($this->pos >= $this->len) {
            return null;
        }
        $s = $this->s;
        $c = $s[$this->pos];
        switch ($c) {
            case '/':
                $n = strcspn($s, self::WS_DELIM, $this->pos + 1);
                $name = substr($s, $this->pos + 1, $n);
                $this->pos += $n + 1;
                if (str_contains($name, '#')) {
                    $name = preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $m): string => chr((int) hexdec($m[1]) & 0xFF), $name) ?? $name;
                }
                return Name::of($name);
            case '(':
                return $this->literal();
            case '<':
                if (($s[$this->pos + 1] ?? '') === '<') {
                    $this->pos += 2;
                    return $this->dict($refs, $depth);
                }
                $end = strpos($s, '>', $this->pos);
                $end = $end === false ? $this->len : $end;
                $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $this->pos + 1, $end - $this->pos - 1)) ?? '';
                $this->pos = $end + 1;
                if (strlen($hex) % 2 === 1) {
                    $hex .= '0';
                }
                return (string) hex2bin($hex);
            case '[':
                $this->pos++;
                $out = [];
                while (true) {
                    $this->skipWs();
                    if ($this->pos >= $this->len) {
                        return $out;
                    }
                    if ($s[$this->pos] === ']') {
                        $this->pos++;
                        return $out;
                    }
                    if ($depth > 64) {
                        $this->pos++;
                        continue;
                    }
                    $before = $this->pos;
                    $v = $this->value($refs, $depth + 1);
                    if ($v instanceof Keyword && in_array($v->word, ['endobj', 'stream', 'endstream', 'obj'], true)) {
                        $this->pos = $before;
                        return $out;
                    }
                    $out[] = $v;
                }
                // no break
            case ']':
            case '>':
            case ')':
            case '{':
            case '}':
                $this->pos++;
                return Keyword::of($c);
        }
        $n = strspn($s, '+-.0123456789', $this->pos);
        if ($n > 0) {
            $tok = substr($s, $this->pos, $n);
            $this->pos += $n;
            if (str_contains($tok, '.')) {
                return (float) $tok;
            }
            if (strlen($tok) > 18) {
                return (float) $tok;
            }
            $int = (int) $tok;
            if ($refs && $int >= 0 && ctype_digit($tok)) {
                $save = $this->pos;
                $this->skipWs();
                $g = strspn($s, '0123456789', $this->pos);
                if ($g > 0 && $g < 6) {
                    $gen = (int) substr($s, $this->pos, $g);
                    $this->pos += $g;
                    $this->skipWs();
                    if (($s[$this->pos] ?? '') === 'R' && strspn($s, self::WS_DELIM, $this->pos + 1, 1) + ($this->pos + 1 >= $this->len ? 1 : 0) > 0) {
                        $this->pos++;
                        return new Ref($int, $gen);
                    }
                }
                $this->pos = $save;
            }
            return $int;
        }
        $n = strcspn($s, self::WS_DELIM, $this->pos);
        if ($n === 0) {
            $this->pos++;
            return Keyword::of($c);
        }
        $word = substr($s, $this->pos, $n);
        $this->pos += $n;
        return match ($word) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => Keyword::of($word),
        };
    }

    private function dict(bool $refs, int $depth): Dict
    {
        $items = [];
        $s = $this->s;
        while (true) {
            $this->skipWs();
            if ($this->pos >= $this->len) {
                break;
            }
            if ($s[$this->pos] === '>') {
                $this->pos += ($s[$this->pos + 1] ?? '') === '>' ? 2 : 1;
                break;
            }
            $before = $this->pos;
            $key = $this->value($refs, $depth + 1);
            if ($key instanceof Keyword && in_array($key->word, ['endobj', 'stream', 'endstream', 'obj'], true)) {
                $this->pos = $before;
                break;
            }
            if (!$key instanceof Name) {
                continue;
            }
            $this->skipWs();
            if ($this->pos < $this->len && $s[$this->pos] === '>') {
                $items[$key->name] = null;
                continue;
            }
            $before = $this->pos;
            $v = $depth > 64 ? null : $this->value($refs, $depth + 1);
            if ($v instanceof Keyword && in_array($v->word, ['endobj', 'stream', 'endstream', 'obj'], true)) {
                $this->pos = $before;
                break;
            }
            $items[$key->name] = $v;
        }
        return new Dict($items);
    }

    private function literal(): string
    {
        $s = $this->s;
        $len = $this->len;
        $p = $this->pos + 1;
        $depth = 1;
        $out = '';
        while ($p < $len) {
            $n = strcspn($s, "()\\\r", $p);
            if ($n > 0) {
                $out .= substr($s, $p, $n);
                $p += $n;
                if ($p >= $len) {
                    break;
                }
            }
            $c = $s[$p];
            if ($c === '(') {
                $depth++;
                $out .= '(';
                $p++;
            } elseif ($c === ')') {
                $p++;
                if (--$depth === 0) {
                    break;
                }
                $out .= ')';
            } elseif ($c === "\r") {
                $out .= "\n";
                $p++;
                if (($s[$p] ?? '') === "\n") {
                    $p++;
                }
            } else {
                $p++;
                $e = $s[$p] ?? '';
                $p++;
                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 'r': $out .= "\r"; break;
                    case 't': $out .= "\t"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\f"; break;
                    case "\r":
                        if (($s[$p] ?? '') === "\n") {
                            $p++;
                        }
                        break;
                    case "\n":
                        break;
                    case '0': case '1': case '2': case '3': case '4': case '5': case '6': case '7':
                        $oct = $e;
                        for ($i = 0; $i < 2 && $p < $len && $s[$p] >= '0' && $s[$p] <= '7'; $i++) {
                            $oct .= $s[$p++];
                        }
                        $out .= chr(((int) octdec($oct)) & 0xFF);
                        break;
                    default:
                        $out .= $e; // \( \) \\ and unknown escapes keep the char
                }
            }
        }
        $this->pos = $p;
        return $out;
    }
}
