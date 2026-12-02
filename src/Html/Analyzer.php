<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Pam\Crawl\Options;
use Pam\Crawl\Result\Link;
use Pam\Crawl\Result\Links;
use Pam\Crawl\Result\Media;
use Pam\Crawl\Result\Table;

/** Links, media, tables and JSON-LD from a page (crawl4ai content_scraping_strategy). */
final class Analyzer
{
    private const array IMAGE_FORMATS = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'];

    /** @var list<Element>|null */
    private ?array $imageElements = null;

    public function __construct(
        private readonly HTMLDocument $doc,
        private readonly string $baseUrl,
        private readonly Options $options,
        private readonly Element $scope,
    ) {
    }

    public function links(): Links
    {
        $baseDomain = Url::domain($this->baseUrl);
        $baseHost = Url::host($this->baseUrl);
        $internal = [];
        $external = [];
        $seen = [];
        foreach ($this->scope->querySelectorAll('a[href], area[href]') as $a) {
            $href = trim((string) $a->getAttribute('href'));
            if ($href === '' || $href[0] === '#' || preg_match('/^(javascript|mailto|tel|data|sms|callto|fax|blob):/i', $href)) {
                continue;
            }
            $url = Url::resolve($this->baseUrl, $href);
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            $key = Url::normalize($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $domain = Url::domain($url);
            $host = Url::host($url);
            $isInternal = $host === $baseHost || ($domain !== '' && $domain === $baseDomain);
            if ($this->options->excludeDomains !== [] && self::inDomains($host, $this->options->excludeDomains)) {
                continue;
            }
            if (!$isInternal && ($this->options->excludeExternalLinks || ($this->options->excludeSocialLinks && Url::isSocial($url)))) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $a->textContent ?? '') ?? '');
            if ($text === '') {
                $text = trim((string) ($a->getAttribute('aria-label') ?? $a->querySelector('img[alt]')?->getAttribute('alt') ?? ''));
            }
            $link = new Link(
                url: self::stripFragment($url),
                text: mb_substr($text, 0, 300),
                title: trim((string) $a->getAttribute('title')),
                rel: strtolower(trim((string) $a->getAttribute('rel'))),
                context: self::context($a),
                internal: $isInternal,
            );
            if ($isInternal) {
                $internal[] = $link;
            } else {
                $external[] = $link;
            }
        }
        return new Links($internal, $external);
    }

    /** @return list<Media> crawl4ai process_image scoring; only score > threshold (2) are kept */
    public function images(int $threshold = 2): array
    {
        $images = $this->imageElements ??= iterator_to_array($this->scope->querySelectorAll('img'), false);
        $total = count($images);
        $out = [];
        $seen = [];
        $baseDomain = Url::domain($this->baseUrl);
        foreach ($images as $index => $img) {
            $style = strtolower((string) $img->getAttribute('style'));
            if (str_contains(str_replace(' ', '', $style), 'display:none')) {
                continue;
            }
            $parent = $img->parentElement;
            if ($parent !== null && in_array($parent->localName, ['button', 'input'], true)) {
                continue;
            }
            $src = Url::imageSource($img);
            if ($src === null || str_starts_with($src, 'data:')) {
                continue;
            }
            $alt = trim((string) $img->getAttribute('alt'));
            $parentClass = strtolower((string) $parent?->getAttribute('class'));
            if (preg_match('/button|icon|logo/', $parentClass . ' ' . strtolower($src) . ' ' . strtolower($alt))) {
                continue;
            }
            $width = self::dimension($img->getAttribute('width'));
            $height = self::dimension($img->getAttribute('height'));
            $srcset = $img->getAttribute('srcset') ?? $img->getAttribute('data-srcset');
            $score = 0;
            $score += $width !== null && $width > 150 ? 1 : 0;
            $score += $height !== null && $height > 150 ? 1 : 0;
            $score += $alt !== '' ? 1 : 0;
            $score += $total > 0 && $index / $total < 0.5 ? 1 : 0;
            $format = '';
            foreach ([$src, (string) $img->getAttribute('data-src'), (string) $srcset] as $candidate) {
                if (preg_match('/\.(' . implode('|', self::IMAGE_FORMATS) . ')(?:[?#\s,]|$)/i', $candidate, $m)) {
                    $format = strtolower($m[1]);
                    break;
                }
            }
            $score += $format !== '' ? 1 : 0;
            $score += $srcset !== null && $srcset !== '' ? 1 : 0;
            $score += $img->closest('picture') !== null ? 1 : 0;
            if ($score <= $threshold) {
                continue;
            }
            $url = Url::resolve($this->baseUrl, $src);
            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            if ($this->options->excludeExternalImages && Url::domain($url) !== $baseDomain) {
                continue;
            }
            $out[] = new Media($url, 'image', $alt, self::description($img), $score, $width, $height, $format, $index);
        }
        return $out;
    }

    /** @return list<Media> */
    public function videos(): array
    {
        return $this->av('video');
    }

    /** @return list<Media> */
    public function audios(): array
    {
        return $this->av('audio');
    }

    /** @return list<Table> crawl4ai DefaultTableExtraction (score >= 7), with a real rowspan/colspan grid */
    public function tables(float $threshold = 7.0): array
    {
        $out = [];
        foreach ($this->scope->querySelectorAll('table') as $table) {
            $score = self::tableScore($table);
            if ($score < $threshold) {
                continue;
            }
            [$headers, $rows] = self::grid($table);
            if ($rows === [] && $headers === []) {
                continue;
            }
            $caption = trim(preg_replace('/\s+/u', ' ', $table->querySelector('caption')->textContent ?? '') ?? '');
            $out[] = new Table($headers, $rows, $caption, trim((string) $table->getAttribute('summary')), $score);
        }
        return $out;
    }

    /** @return list<array<mixed>> JSON-LD nodes as decoded (keys are normally strings) */
    public function jsonLd(): array
    {
        $out = [];
        foreach ($this->doc->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $json = trim($script->textContent ?? '');
            $data = json_decode($json, true);
            if ($data === null) {
                $data = json_decode(preg_replace('/[\x00-\x1F]/', ' ', $json) ?? '', true);
            }
            if (!is_array($data)) {
                continue;
            }
            $items = array_is_list($data) ? $data : [$data];
            foreach ($items as $item) {
                if (is_array($item) && isset($item['@graph']) && is_array($item['@graph'])) {
                    foreach ($item['@graph'] as $node) {
                        if (is_array($node)) {
                            $out[] = $node;
                        }
                    }
                } elseif (is_array($item)) {
                    $out[] = $item;
                }
            }
        }
        return $out;
    }

    /** @return list<Media> */
    private function av(string $tag): array
    {
        $out = [];
        $seen = [];
        foreach ($this->scope->querySelectorAll($tag) as $el) {
            $sources = [];
            if (($src = $el->getAttribute('src')) !== null && $src !== '') {
                $sources[] = $src;
            }
            foreach ($el->querySelectorAll('source[src]') as $source) {
                $sources[] = (string) $source->getAttribute('src');
            }
            foreach ($sources as $src) {
                $url = Url::resolve($this->baseUrl, $src);
                if (isset($seen[$url])) {
                    continue;
                }
                $seen[$url] = true;
                $out[] = new Media($url, $tag, (string) ($el->getAttribute('title') ?? ''), self::description($el), 0, self::dimension($el->getAttribute('width')), self::dimension($el->getAttribute('height')));
            }
        }
        // embedded players (YouTube/Vimeo) are videos too
        if ($tag === 'video') {
            foreach ($this->scope->querySelectorAll('iframe[src]') as $frame) {
                $src = Url::resolve($this->baseUrl, (string) $frame->getAttribute('src'));
                if (preg_match('#youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/|dailymotion\.com/embed/|loom\.com/embed/|wistia#i', $src) && !isset($seen[$src])) {
                    $seen[$src] = true;
                    $out[] = new Media($src, 'video', (string) ($frame->getAttribute('title') ?? ''), '', 0);
                }
            }
        }
        return $out;
    }

    private static function tableScore(Element $table): float
    {
        $score = 0.0;
        $thead = self::child($table, 'thead');
        if ($thead !== null) {
            $score += 2;
        }
        if (self::child($table, 'tbody') !== null) {
            $score += 1;
        }
        $firstRow = null;
        foreach (\Pam\Crawl\Markdown\Tables::rows($table) as $cells) {
            $firstRow = $cells;
            break;
        }
        if ($table->querySelector('th') !== null) {
            $score += 2;
            if ($thead !== null || ($firstRow !== null && ($firstRow[0] ?? null)?->localName === 'th')) {
                $score += 1;
            }
        }
        if ($table->querySelector('table') !== null) {
            $score -= 3;
        }
        $role = strtolower((string) $table->getAttribute('role'));
        if ($role === 'presentation' || $role === 'none') {
            $score -= 3;
        }
        $counts = [];
        foreach (\Pam\Crawl\Markdown\Tables::rows($table) as $row) {
            $counts[] = count($row);
        }
        if ($counts === []) {
            return -INF;
        }
        $mean = array_sum($counts) / count($counts);
        $variance = array_sum(array_map(static fn ($c) => ($c - $mean) ** 2, $counts)) / count($counts);
        if ($variance < 1) {
            $score += 2;
        }
        if ($table->querySelector('caption') !== null) {
            $score += 2;
        }
        if ($table->hasAttribute('summary')) {
            $score += 1;
        }
        $text = mb_strlen(trim($table->textContent ?? ''));
        $tags = count($table->getElementsByTagName('*'));
        $ratio = $text / max(1, $tags);
        $score += $ratio > 20 ? 3 : ($ratio > 10 ? 2 : 0);
        foreach ($table->attributes as $attr) {
            if (str_starts_with($attr->name, 'data-')) {
                $score += 0.5;
            }
        }
        if (count($counts) >= 2 && $mean >= 2) {
            $score += 2;
        }
        return $score;
    }

    /** @return array{list<string>, list<list<string>>} */
    private static function grid(Element $table): array
    {
        $grid = [];
        $isHeaderRow = [];
        $pending = []; // column => [remaining rows, text]
        $r = 0;
        foreach (\Pam\Crawl\Markdown\Tables::rows($table) as $cells) {
            $row = [];
            $col = 0;
            $allTh = $cells !== [];
            $place = static function () use (&$pending, &$row, &$col): void {
                while (isset($pending[$col])) {
                    $row[$col] = $pending[$col][1];
                    if (--$pending[$col][0] <= 0) {
                        unset($pending[$col]);
                    }
                    ++$col;
                }
            };
            foreach ($cells as $cell) {
                $place();
                $allTh = $allTh && $cell->localName === 'th';
                $text = trim(preg_replace('/\s+/u', ' ', $cell->textContent ?? '') ?? '');
                $colspan = max(1, min(1000, (int) ($cell->getAttribute('colspan') ?? 1)));
                $rowspan = max(1, min(1000, (int) ($cell->getAttribute('rowspan') ?? 1)));
                for ($s = 0; $s < $colspan; ++$s) {
                    $row[$col] = $text;
                    if ($rowspan > 1) {
                        $pending[$col] = [$rowspan - 1, $text];
                    }
                    ++$col;
                }
            }
            $place();
            ksort($row);
            $grid[$r] = array_values($row);
            $isHeaderRow[$r] = $allTh || ($cells !== [] && $cells[0]->parentElement?->parentElement?->localName === 'thead');
            ++$r;
        }
        if ($grid === []) {
            return [[], []];
        }
        $headers = [];
        if ($isHeaderRow[0] ?? false) {
            $headers = array_shift($grid);
            array_shift($isHeaderRow);
        }
        $width = max(count($headers), ...array_map('count', $grid ?: [[]]));
        if ($headers === []) {
            $headers = array_map(static fn (int $i): string => 'Column ' . ($i + 1), range(0, max(0, $width - 1)));
        }
        $rows = array_map(static fn (array $row): array => array_pad(array_slice($row, 0, $width), $width, ''), array_values($grid));
        return [array_pad($headers, $width, ''), $rows];
    }

    private static function child(Element $parent, string $tag): ?Element
    {
        for ($c = $parent->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
            if ($c->localName === $tag) {
                return $c;
            }
        }
        return null;
    }

    private static function context(Element $a): string
    {
        $block = $a->closest('p, li, td, dd, h1, h2, h3, h4, h5, h6, figcaption, blockquote');
        if ($block === null) {
            return '';
        }
        $text = trim(preg_replace('/\s+/u', ' ', $block->textContent ?? '') ?? '');
        return mb_strlen($text) > 240 ? mb_substr($text, 0, 240) . '…' : $text;
    }

    private static function description(Element $el): string
    {
        $figure = $el->closest('figure');
        $caption = $figure?->querySelector('figcaption')?->textContent;
        if ($caption !== null && trim($caption) !== '') {
            return trim(preg_replace('/\s+/u', ' ', $caption) ?? '');
        }
        for ($p = $el->parentElement, $i = 0; $p !== null && $i < 4; $p = $p->parentElement, ++$i) {
            $text = trim(preg_replace('/\s+/u', ' ', $p->textContent ?? '') ?? '');
            if ($text !== '') {
                return mb_strlen($text) > 200 ? mb_substr($text, 0, 200) . '…' : $text;
            }
        }
        return '';
    }

    private static function dimension(?string $value): ?int
    {
        return $value !== null && ctype_digit(trim($value)) ? (int) trim($value) : null;
    }

    private static function stripFragment(string $url): string
    {
        $hash = strpos($url, '#');
        return $hash === false ? $url : substr($url, 0, $hash);
    }

    /** @param list<string> $domains */
    private static function inDomains(string $host, array $domains): bool
    {
        foreach ($domains as $d) {
            $d = strtolower(ltrim($d, '.'));
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }
        return false;
    }
}
