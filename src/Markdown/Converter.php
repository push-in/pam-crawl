<?php

declare(strict_types=1);

namespace Pam\Crawl\Markdown;

use Dom\Element;
use Dom\Node;
use Dom\Text;
use Pam\Crawl\Html\Url;

/**
 * Single-pass HTML → GitHub-flavoured Markdown over the lexbor DOM.
 * Links are emitted as markers so the plain and citation variants
 * (crawl4ai: raw_markdown / markdown_with_citations / references_markdown)
 * come out of the same walk.
 */
final class Converter
{
    private const array SKIP = [
        'script' => 1, 'style' => 1, 'noscript' => 1, 'template' => 1, 'svg' => 1, 'canvas' => 1,
        'iframe' => 1, 'object' => 1, 'embed' => 1, 'head' => 1, 'meta' => 1, 'link' => 1,
        'button' => 1, 'input' => 1, 'select' => 1, 'textarea' => 1, 'option' => 1, 'dialog' => 1, 'map' => 1,
    ];
    private const array BLOCK = [
        'p' => 1, 'div' => 1, 'section' => 1, 'article' => 1, 'main' => 1, 'header' => 1, 'footer' => 1,
        'nav' => 1, 'aside' => 1, 'figure' => 1, 'figcaption' => 1, 'address' => 1, 'details' => 1,
        'summary' => 1, 'form' => 1, 'fieldset' => 1, 'center' => 1, 'body' => 1, 'html' => 1, 'hgroup' => 1,
        'caption' => 1, 'legend' => 1, 'search' => 1,
    ];

    /** @var list<array{string, string}> url, title */
    private array $links = [];
    /** @var array<string, int> */
    private array $linkIndex = [];

    public function __construct(
        private readonly string $baseUrl = '',
        private readonly bool $includeImages = true,
        private readonly bool $includeLinks = true,
    ) {
    }

    public function convert(Node $root): Markdown
    {
        $this->links = [];
        $this->linkIndex = [];
        $body = $this->children($root, new Context());
        $body = self::tidy($body);

        $raw = preg_replace_callback('/\x01(.*?)\x02(\d+)\x03/s', function (array $m): string {
            [$url, $title] = $this->links[(int) $m[2]];
            $text = trim($m[1]);
            if ($text === '') {
                return '';
            }
            return '[' . $text . '](' . self::escapeUrl($url) . ($title !== '' ? ' "' . str_replace('"', '\"', $title) . '"' : '') . ')';
        }, $body) ?? $body;

        $cited = preg_replace_callback('/\x01(.*?)\x02(\d+)\x03/s', static function (array $m): string {
            $text = trim($m[1]);
            return $text === '' ? '' : $text . '⟨' . ((int) $m[2] + 1) . '⟩';
        }, $body) ?? $body;

        $references = '';
        if ($this->links !== []) {
            $lines = ["## References", ''];
            foreach ($this->links as $i => [$url, $title]) {
                $lines[] = '⟨' . ($i + 1) . '⟩ ' . $url . ($title !== '' ? ': ' . $title : '');
            }
            $references = implode("\n", $lines) . "\n";
        }

        return new Markdown($raw, $cited, $references);
    }

    /** @phpstan-impure collects links into $this->links */
    private function children(Node $node, Context $ctx): string
    {
        $out = '';
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            $out .= $this->node($child, $ctx);
        }
        return $out;
    }

    private function node(Node $node, Context $ctx): string
    {
        if ($node instanceof Text) {
            $text = $node->data;
            if ($ctx->pre) {
                return $text;
            }
            $text = preg_replace('/[ \t\r\n\f\x{00A0}]+/u', ' ', $text) ?? $text;
            return $ctx->code ? $text : self::escape($text);
        }
        if (!$node instanceof Element) {
            return '';
        }
        $tag = $node->localName;
        if (isset(self::SKIP[$tag]) || $node->hasAttribute('hidden') || strtolower((string) $node->getAttribute('aria-hidden')) === 'true') {
            return '';
        }
        $style = $node->getAttribute('style');
        if ($style !== null && preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i', $style)) {
            return '';
        }

        switch ($tag) {
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $text = trim(self::oneLine($this->children($node, $ctx->inline())));
                return $text === '' ? '' : "\n\n" . str_repeat('#', (int) $tag[1]) . ' ' . $text . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong': case 'b':
                return self::wrap($this->children($node, $ctx), '**');
            case 'em': case 'i': case 'cite': case 'dfn':
                return self::wrap($this->children($node, $ctx), '*');
            case 'del': case 's': case 'strike':
                return self::wrap($this->children($node, $ctx), '~~');
            case 'mark':
                return self::wrap($this->children($node, $ctx), '==');
            case 'sub': case 'sup':
                return $this->children($node, $ctx);
            case 'code': case 'kbd': case 'samp': case 'tt':
                if ($ctx->pre) {
                    return $this->children($node, $ctx);
                }
                $code = trim($this->children($node, $ctx->withCode()));
                if ($code === '') {
                    return '';
                }
                $fence = str_contains($code, '`') ? '`` ' : '`';
                return $fence . $code . strrev($fence);
            case 'pre':
                return $this->pre($node, $ctx);
            case 'a':
                return $this->anchor($node, $ctx);
            case 'img':
                return $this->image($node);
            case 'picture':
                $img = $node->querySelector('img');
                return $img !== null ? $this->image($img) : '';
            case 'ul': case 'ol': case 'menu':
                return $this->listBlock($node, $ctx);
            case 'li':
                return $this->children($node, $ctx);
            case 'blockquote':
                $inner = self::tidy($this->children($node, $ctx));
                if ($inner === '') {
                    return '';
                }
                return "\n\n" . preg_replace('/^/m', '> ', $inner) . "\n\n";
            case 'table':
                return $this->table($node, $ctx);
            case 'dl':
                return "\n\n" . $this->children($node, $ctx) . "\n\n";
            case 'dt':
                return "\n**" . trim(self::oneLine($this->children($node, $ctx->inline()))) . "**\n";
            case 'dd':
                return ': ' . trim(self::oneLine($this->children($node, $ctx->inline()))) . "\n";
            case 'q':
                return '"' . $this->children($node, $ctx) . '"';
            case 'abbr':
                $title = trim((string) $node->getAttribute('title'));
                $text = $this->children($node, $ctx);
                return $title !== '' && $title !== trim($text) ? $text . ' (' . $title . ')' : $text;
            case 'video': case 'audio':
                $src = $node->getAttribute('src') ?? $node->querySelector('source')?->getAttribute('src');
                return $src && $this->includeLinks ? "\n\n[" . $tag . '](' . self::escapeUrl(Url::resolve($this->baseUrl, $src)) . ")\n\n" : '';
        }

        $inner = $this->children($node, $ctx);
        return isset(self::BLOCK[$tag]) ? "\n\n" . $inner . "\n\n" : $inner;
    }

    private function anchor(Element $node, Context $ctx): string
    {
        $text = $this->children($node, $ctx->inLinkContext());
        $href = trim((string) $node->getAttribute('href'));
        if (!$this->includeLinks || $href === '' || $ctx->inLink || str_starts_with($href, '#') || preg_match('/^(javascript|data|vbscript):/i', $href)) {
            return $text;
        }
        if (trim($text) === '') {
            return '';
        }
        $url = Url::resolve($this->baseUrl, $href);
        $title = trim(preg_replace('/\s+/', ' ', (string) $node->getAttribute('title')) ?? '');
        $key = $url . "\0" . $title;
        $index = $this->linkIndex[$key] ??= array_push($this->links, [$url, $title]) - 1;
        // keep block content of card-style links readable: flatten to one line
        return "\x01" . self::oneLine($text) . "\x02" . $index . "\x03";
    }

    private function image(Element $node): string
    {
        if (!$this->includeImages) {
            return '';
        }
        $src = Url::imageSource($node);
        if ($src === null || str_starts_with($src, 'data:')) {
            return '';
        }
        $alt = trim(preg_replace('/\s+/', ' ', (string) $node->getAttribute('alt')) ?? '');
        return '![' . str_replace(['[', ']'], ['\[', '\]'], $alt) . '](' . self::escapeUrl(Url::resolve($this->baseUrl, $src)) . ')';
    }

    private function pre(Element $node, Context $ctx): string
    {
        $code = $node->textContent ?? '';
        $code = rtrim(str_replace("\r\n", "\n", $code), "\n");
        if (trim($code) === '') {
            return '';
        }
        $lang = '';
        foreach ([$node->querySelector('code'), $node, $node->parentElement] as $el) {
            if ($el === null) {
                continue;
            }
            $declared = $el->getAttribute('data-language') ?? $el->getAttribute('data-lang');
            if ($declared !== null && preg_match('/^[\w+#.-]{1,20}$/', $declared)) {
                $lang = strtolower($declared);
                break;
            }
            if (preg_match('/(?:^|\s)(?:language|lang|highlight-source|highlight|brush:)-?([\w+#-]{1,20})/i', (string) $el->getAttribute('class'), $m)) {
                $lang = strtolower($m[1]);
                break;
            }
        }
        $fence = str_contains($code, '```') ? '~~~~' : '```';
        $body = $fence . $lang . "\n" . $code . "\n" . $fence;
        if ($ctx->listDepth > 0) {
            return "\n\n" . $body . "\n\n";
        }
        return "\n\n" . $body . "\n\n";
    }

    private function listBlock(Element $node, Context $ctx): string
    {
        $ordered = $node->localName === 'ol';
        $n = $ordered ? max(1, (int) ($node->getAttribute('start') ?? 1)) : 0;
        $items = [];
        $child = $ctx->deeper();
        for ($li = $node->firstElementChild; $li !== null; $li = $li->nextElementSibling) {
            if ($li->localName !== 'li') {
                $other = trim(self::tidy($this->node($li, $child)));
                if ($other !== '') {
                    $items[] = $other;
                }
                continue;
            }
            $text = trim(self::tidy($this->children($li, $child)));
            if ($text === '') {
                continue;
            }
            $marker = $ordered ? ($n++) . '. ' : '- ';
            $indent = str_repeat(' ', strlen($marker));
            $lines = explode("\n", $text);
            $first = array_shift($lines);
            $rest = array_map(static fn (string $l): string => $l === '' ? '' : $indent . $l, $lines);
            $items[] = $marker . $first . ($rest !== [] ? "\n" . implode("\n", $rest) : '');
        }
        if ($items === []) {
            return '';
        }
        return "\n\n" . implode("\n", $items) . "\n\n";
    }

    private function table(Element $node, Context $ctx): string
    {
        $rows = [];
        $headerRow = null;
        foreach (Tables::rows($node) as $i => $row) {
            $cells = [];
            $isHeader = true;
            foreach ($row as $cell) {
                $isHeader = $isHeader && $cell->localName === 'th';
                $text = trim(self::oneLine(self::tidy($this->children($cell, $ctx->inline()))));
                $cells[] = str_replace('|', '\|', $text);
                $span = max(1, min(20, (int) ($cell->getAttribute('colspan') ?? 1)));
                for ($s = 1; $s < $span; ++$s) {
                    $cells[] = '';
                }
            }
            if ($cells === [] || implode('', $cells) === '') {
                continue;
            }
            if ($headerRow === null && $rows === [] && $isHeader) {
                $headerRow = $cells;
                continue;
            }
            $rows[] = $cells;
        }
        if ($rows === [] && $headerRow === null) {
            return '';
        }
        // single-column layout tables read better as plain paragraphs
        $width = max([1, ...array_map('count', [...$rows, ...($headerRow !== null ? [$headerRow] : [])])]);
        if ($width === 1) {
            return "\n\n" . implode("\n\n", array_map(static fn (array $r): string => $r[0], [...($headerRow !== null ? [$headerRow] : []), ...$rows])) . "\n\n";
        }
        $headerRow ??= array_shift($rows);
        $pad = static fn (array $r): array => array_pad(array_slice($r, 0, $width), $width, '');
        $out = '| ' . implode(' | ', $pad($headerRow)) . " |\n|" . str_repeat(' --- |', $width) . "\n";
        foreach ($rows as $r) {
            $out .= '| ' . implode(' | ', $pad($r)) . " |\n";
        }
        $caption = $node->querySelector('caption');
        $title = $caption !== null ? trim(self::oneLine($caption->textContent ?? '')) : '';
        return "\n\n" . ($title !== '' ? '**' . $title . "**\n\n" : '') . $out . "\n";
    }

    private static function wrap(string $text, string $mark): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return $text;
        }
        $lead = str_starts_with($text, ' ') ? ' ' : '';
        $trail = str_ends_with($text, ' ') ? ' ' : '';
        return $lead . $mark . $trimmed . $mark . $trail;
    }

    private static function oneLine(string $text): string
    {
        return preg_replace('/\s*\n\s*/', ' ', $text) ?? $text;
    }

    private static function escape(string $text): string
    {
        // only escape what would actually change rendering
        $text = str_replace('*', '\*', $text);
        return preg_replace('/^(\s*)([#>+-]|\d+\.)(\s)/', '$1\\\\$2$3', $text) ?? $text;
    }

    private static function escapeUrl(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }

    public static function tidy(string $markdown): string
    {
        $markdown = preg_replace('/[ \t]+\n/', "\n", $markdown) ?? $markdown;
        $markdown = preg_replace('/\n[ \t]+(?=\n)/', "\n", $markdown) ?? $markdown;
        // keep hard breaks ("  \n") inside paragraphs only
        $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown) ?? $markdown;
        // lines that start with a stray space inside paragraphs
        $markdown = preg_replace('/(?<=\n\n) +(?=[^\s-])/', '', $markdown) ?? $markdown;
        return trim($markdown);
    }
}
