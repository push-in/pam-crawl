<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;
use Pam\Crawl\Html\Dom;
use Pam\Crawl\Page;

/**
 * Main-content extraction (default for `$page->content`), better than crawl4ai's
 * pruning-only fit_markdown:
 *  1. score paragraph-like blocks and propagate to ancestors (Readability-style),
 *     weighting by class/id hints and penalizing link density;
 *  2. take the best container plus qualifying siblings;
 *  3. strip boilerplate inside it (nav, share, related, TOC, edit links,
 *     link-dense lists) and restore the page's <h1> if it lived outside.
 */
final class MainContentFilter implements Filter
{
    private const string NEGATIVE = '/(^|[\s_-])(nav|navbar|navigation|menu|footer|sidebar|side-bar|widget|ads?|advert\w*|banner|sponsor\w*|promo\w*|comments?|social|share|sharing|related|recommend\w*|breadcrumbs?|cookie\w*|consent|popup|modal|newsletter|subscribe|signup|login|toolbar|pagination|pager|skip(-link)?|masthead|outbrain|taboola|editsection|mw-editsection|navbox|catlinks|printfooter|sitesub|jump-to|hatnote|noprint|toc|table-of-contents|vector-\w+|mw-jump|site-header|site-footer|header-nav|footer-nav|disclaimer|feedback|rating|tags|tag-list|author-bio|follow|discuss|usernotes|user-notes|allnotes|comment-list|replies|disqus|giscus)($|[\s_-])/i';
    private const string POSITIVE = '/(^|[\s_-])(article|content|main|post|entry|story|body|text|prose|markdown|blog|documentation|docs?|page-content|mw-parser-output|rst-content|section|refentry|refsect\d?|layout-content)($|[\s_-])/i';
    private const array BLOCKS = ['p', 'pre', 'td', 'blockquote', 'dd', 'li', 'h2', 'h3'];
    private const array REMOVE = ['nav', 'aside', 'form', 'footer', 'dialog', 'button', 'select', 'input', 'textarea', 'label'];

    public function apply(Element $root, Page $page): Element
    {
        $doc = Dom::document($root);
        $best = $this->candidate($root);
        $container = $doc->createElement('div');

        // the page title often sits in a <header> above the article body
        if ($best->querySelector('h1') === null) {
            $h1s = iterator_to_array($root->querySelectorAll('h1'), false);
            if (count($h1s) === 1) {
                $container->appendChild($h1s[0]->cloneNode(true));
            }
        }
        $container->appendChild($best->cloneNode(true));
        $this->clean($container);
        return $container;
    }

    private function candidate(Element $root): Element
    {
        /** @var \SplObjectStorage<Element, float> $scores */
        $scores = new \SplObjectStorage();
        foreach ($root->querySelectorAll(implode(',', self::BLOCKS)) as $block) {
            if ($this->hidden($block)) {
                continue;
            }
            $text = trim($block->textContent ?? '');
            $length = mb_strlen($text);
            if ($length < 25 || $block->closest('nav, aside, footer, form') !== null) {
                continue;
            }
            $score = 1 + substr_count($text, ',') + substr_count($text, '，') + min(intdiv($length, 100), 3);
            $score *= 1 - $this->linkDensity($block);
            $ancestor = $block->parentElement;
            for ($level = 0; $ancestor !== null && $level < 4; ++$level, $ancestor = $ancestor->parentElement) {
                if (!$scores->offsetExists($ancestor)) {
                    $scores[$ancestor] = $this->initial($ancestor);
                }
                $scores[$ancestor] += $score / ($level === 0 ? 1 : ($level === 1 ? 2 : $level * 3));
                if ($ancestor === $root) {
                    break;
                }
            }
        }

        $best = null;
        $bestScore = 0.0;
        foreach ($scores as $el) {
            $final = $scores[$el] * (1 - $this->linkDensity($el));
            if ($final > $bestScore) {
                $best = $el;
                $bestScore = $final;
            }
        }
        if ($best === null) {
            return $root->querySelector('main, article, [role="main"]') ?? $root;
        }
        // a lone <main>/<article> that contains the winner is the natural boundary
        $semantic = $best->closest('article, main, [role="main"]');
        if ($semantic !== null && $semantic !== $root && mb_strlen($semantic->textContent ?? '') < 3 * mb_strlen($best->textContent ?? '') + 2000) {
            return $semantic;
        }
        // climb while the parent is mostly this candidate (wrapper divs)
        while (($parent = $best->parentElement) !== null && $parent !== $root
            && mb_strlen(trim($best->textContent ?? '')) > 0.8 * mb_strlen(trim($parent->textContent ?? ''))) {
            $best = $parent;
        }
        // merge siblings that also look like content (multi-part articles)
        $parent = $best->parentElement;
        if ($parent !== null && $parent !== $root->parentElement) {
            $threshold = max(10.0, $bestScore * 0.2);
            $siblings = [];
            for ($s = $parent->firstElementChild; $s !== null; $s = $s->nextElementSibling) {
                if ($s === $best) {
                    $siblings[] = $s;
                    continue;
                }
                $score = $scores->offsetExists($s) ? $scores[$s] * (1 - $this->linkDensity($s)) : 0.0;
                $text = trim($s->textContent ?? '');
                $isParagraph = $s->localName === 'p' && mb_strlen($text) > 80 && $this->linkDensity($s) < 0.25;
                if ($score >= $threshold || $isParagraph) {
                    $siblings[] = $s;
                }
            }
            if (count($siblings) > 1) {
                $wrapper = Dom::document($root)->createElement('div');
                foreach ($siblings as $s) {
                    $wrapper->appendChild($s->cloneNode(true));
                }
                return $wrapper;
            }
        }
        return $best;
    }

    private function clean(Element $container): void
    {
        foreach (iterator_to_array($container->querySelectorAll(implode(',', self::REMOVE)), false) as $el) {
            $el->remove();
        }
        foreach (iterator_to_array($container->querySelectorAll('[class], [id], [role]'), false) as $el) {
            if ($el->parentElement === null && $el !== $container) {
                continue;
            }
            $hint = $el->getAttribute('class') . ' ' . $el->getAttribute('id') . ' ' . $el->getAttribute('role');
            if (preg_match(self::NEGATIVE, $hint) && !preg_match(self::POSITIVE, $hint) && !$this->isHeadingOrCode($el)) {
                $el->remove();
            } elseif ($this->hidden($el)) {
                $el->remove();
            }
        }
        // link farms: lists/blocks that are mostly links and short on prose
        foreach (iterator_to_array($container->querySelectorAll('ul, ol, div, section, table, p'), false) as $el) {
            if ($el->closest('pre, code') !== null) {
                continue;
            }
            $text = trim($el->textContent ?? '');
            $length = mb_strlen($text);
            if ($length === 0) {
                if ($el->querySelector('img, picture, video, iframe, pre, table') === null) {
                    $el->remove();
                }
                continue;
            }
            $density = $this->linkDensity($el);
            $links = $el->getElementsByTagName('a')->length;
            if (($density > 0.65 && $links >= 3 && $length < 2000) || ($density > 0.85 && $length < 400)) {
                $el->remove();
            }
        }
        // "Jump to content", "Skip to main content"
        foreach (iterator_to_array($container->querySelectorAll('a[href^="#"]'), false) as $a) {
            if (preg_match('/^(skip|jump) to/i', trim($a->textContent ?? ''))) {
                $a->remove();
            }
        }
    }

    private function initial(Element $el): float
    {
        $score = match ($el->localName) {
            'div', 'article', 'main', 'section' => 5.0,
            'pre', 'td', 'blockquote' => 3.0,
            'address', 'ol', 'ul', 'dl', 'dd', 'dt', 'li', 'form' => -3.0,
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'th' => -5.0,
            'body' => -10.0,
            default => 0.0,
        };
        $hint = $el->getAttribute('class') . ' ' . $el->getAttribute('id');
        if (trim($hint) !== '') {
            if (preg_match(self::NEGATIVE, $hint)) {
                $score -= 25;
            }
            if (preg_match(self::POSITIVE, $hint)) {
                $score += 25;
            }
        }
        if ($el->localName === 'article' || $el->localName === 'main' || $el->getAttribute('role') === 'main') {
            $score += 10;
        }
        return $score;
    }

    private function linkDensity(Element $el): float
    {
        $text = mb_strlen(trim(preg_replace('/\s+/u', ' ', $el->textContent ?? '') ?? ''));
        if ($text === 0) {
            return 0.0;
        }
        $links = 0;
        foreach ($el->getElementsByTagName('a') as $a) {
            $href = (string) $a->getAttribute('href');
            // in-page anchors (footnotes, TOC) weigh less
            $weight = str_starts_with($href, '#') ? 0.3 : 1.0;
            $links += $weight * mb_strlen(trim(preg_replace('/\s+/u', ' ', $a->textContent ?? '') ?? ''));
        }
        return min(1.0, $links / $text);
    }

    private function hidden(Element $el): bool
    {
        if ($el->hasAttribute('hidden') || $el->getAttribute('aria-hidden') === 'true') {
            return true;
        }
        $style = (string) $el->getAttribute('style');
        return $style !== '' && (bool) preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i', $style);
    }

    private function isHeadingOrCode(Element $el): bool
    {
        return (bool) preg_match('/^(h[1-6]|pre|code|table|figure|img|picture)$/', $el->localName);
    }
}
