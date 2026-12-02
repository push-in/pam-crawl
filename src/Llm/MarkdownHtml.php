<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/**
 * @internal Minimal Markdown -> HTML (headings, paragraphs, lists, quotes, fenced code,
 * pipe tables, rules, links, images, emphasis, inline code) so LLM-written Markdown can
 * re-enter the DOM pipeline and come back out of the Markdown converter unchanged.
 */
final class MarkdownHtml
{
    public static function render(string $markdown): string
    {
        $lines = preg_split('/\R/u', str_replace("\t", '    ', $markdown)) ?: [];
        $html = '';
        $n = count($lines);
        for ($i = 0; $i < $n;) {
            $line = $lines[$i];
            if (trim($line) === '') {
                ++$i;
                continue;
            }
            if (preg_match('/^\s*(```|~~~)\s*([\w+-]*)/', $line, $m)) {
                $fence = $m[1];
                $code = [];
                for (++$i; $i < $n && !str_starts_with(ltrim($lines[$i]), $fence); ++$i) {
                    $code[] = $lines[$i];
                }
                ++$i;
                $class = $m[2] !== '' ? ' class="language-' . self::esc($m[2]) . '"' : '';
                $html .= '<pre><code' . $class . '>' . self::esc(implode("\n", $code)) . "</code></pre>\n";
                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
                $level = strlen($m[1]);
                $html .= "<h$level>" . self::inline($m[2]) . "</h$level>\n";
                ++$i;
                continue;
            }
            if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line)) {
                $html .= "<hr>\n";
                ++$i;
                continue;
            }
            if (str_starts_with(ltrim($line), '>')) {
                $quote = [];
                for (; $i < $n && str_starts_with(ltrim($lines[$i]), '>'); ++$i) {
                    $quote[] = preg_replace('/^\s*>\s?/', '', $lines[$i]);
                }
                $html .= '<blockquote>' . self::render(implode("\n", $quote)) . "</blockquote>\n";
                continue;
            }
            if (str_contains($line, '|') && isset($lines[$i + 1]) && preg_match('/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/', $lines[$i + 1])) {
                $head = self::cells($line);
                $html .= '<table><thead><tr>' . implode('', array_map(static fn ($c) => '<th>' . self::inline($c) . '</th>', $head)) . '</tr></thead><tbody>';
                for ($i += 2; $i < $n && str_contains($lines[$i], '|') && trim($lines[$i]) !== ''; ++$i) {
                    $html .= '<tr>' . implode('', array_map(static fn ($c) => '<td>' . self::inline($c) . '</td>', self::cells($lines[$i]))) . '</tr>';
                }
                $html .= "</tbody></table>\n";
                continue;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+/', $line)) {
                [$list, $i] = self::list($lines, $i);
                $html .= $list;
                continue;
            }
            $para = [];
            for (; $i < $n && trim($lines[$i]) !== '' && !preg_match('/^(#{1,6}\s|\s*```|\s*~~~|\s*>|\s*([-*+]|\d+[.)])\s+)/', $lines[$i]); ++$i) {
                $para[] = trim($lines[$i]);
            }
            if ($para === []) {
                $para[] = trim($lines[$i++]);
            }
            $html .= '<p>' . self::inline(implode("\n", $para)) . "</p>\n";
        }
        return $html;
    }

    /**
     * @param list<string> $lines
     * @return array{0: string, 1: int}
     */
    private static function list(array $lines, int $i): array
    {
        if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+/', $lines[$i], $m) !== 1) {
            return ['', $i + 1]; // unreachable: callers only call on list lines
        }
        $indent = strlen($m[1]);
        $ordered = ctype_digit($m[2][0]);
        $tag = $ordered ? 'ol' : 'ul';
        $html = "<$tag>";
        $n = count($lines);
        $open = false;
        while ($i < $n) {
            $line = $lines[$i];
            if (trim($line) === '') {
                if (isset($lines[$i + 1]) && preg_match('/^(\s*)([-*+]|\d+[.)])\s+/', $lines[$i + 1], $next) && strlen($next[1]) >= $indent) {
                    ++$i;
                    continue;
                }
                break;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $mm)) {
                $depth = strlen($mm[1]);
                if ($depth > $indent) {
                    [$nested, $i] = self::list($lines, $i);
                    $html .= $nested;
                    continue;
                }
                if ($depth < $indent) {
                    break;
                }
                if ($open) {
                    $html .= '</li>';
                }
                $html .= '<li>' . self::inline($mm[3]);
                $open = true;
                ++$i;
                continue;
            }
            if (strlen($line) - strlen(ltrim($line)) > $indent) {
                $html .= ' ' . self::inline(trim($line));
                ++$i;
                continue;
            }
            break;
        }
        if ($open) {
            $html .= '</li>';
        }
        return [$html . "</$tag>\n", $i];
    }

    /** @return list<string> */
    private static function cells(string $row): array
    {
        $row = trim($row);
        $row = preg_replace('/^\||\|$/', '', $row) ?? $row;
        return array_map('trim', preg_split('/(?<!\\\\)\|/', $row) ?: []);
    }

    private static function inline(string $text): string
    {
        $codes = [];
        $text = (string) preg_replace_callback('/`([^`]+)`/', static function ($m) use (&$codes) {
            $codes[] = '<code>' . self::esc($m[1]) . '</code>';
            return "\x01" . (count($codes) - 1) . "\x02";
        }, $text);
        $text = self::esc($text);
        $text = (string) preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/', static fn ($m) =>
            '<img src="' . $m[2] . '" alt="' . $m[1] . '"' . (isset($m[3]) && $m[3] !== '' ? ' title="' . $m[3] . '"' : '') . '>', $text);
        $text = (string) preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/', static fn ($m) =>
            '<a href="' . $m[2] . '"' . (isset($m[3]) && $m[3] !== '' ? ' title="' . $m[3] . '"' : '') . '>' . $m[1] . '</a>', $text);
        $text = (string) preg_replace('/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/u', '<strong>$2</strong>', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?!\*)|(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?!\w)/u', '<em>$1$2</em>', $text);
        $text = str_replace("\n", "<br>\n", $text);
        return (string) preg_replace_callback("/\x01(\d+)\x02/", static fn ($m) => $codes[(int) $m[1]], $text);
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
