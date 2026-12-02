<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;
use Dom\Text;
use Pam\Crawl\Page;

/**
 * crawl4ai PruningContentFilter, improved:
 *  - linear-time metrics (Stats) instead of re-serializing every node;
 *  - link density counts all descendant link text (crawl4ai: direct <a> only);
 *  - class/id hints actually score (crawl4ai's class_id term is always 0) and
 *    positive hints (article/content/post...) are rewarded;
 *  - <header>/<footer> inside <article>/<main> are kept (article titles, bylines).
 */
final class PruningFilter implements Filter
{
    private const array TAG_WEIGHT = [
        'div' => 0.5, 'p' => 1.0, 'article' => 1.5, 'main' => 1.5, 'section' => 1.0, 'span' => 0.3,
        'li' => 0.5, 'ul' => 0.5, 'ol' => 0.5, 'h1' => 1.2, 'h2' => 1.1, 'h3' => 1.0, 'h4' => 0.9,
        'h5' => 0.8, 'h6' => 0.7, 'pre' => 1.2, 'blockquote' => 1.0, 'table' => 1.0, 'figure' => 0.8,
        'dl' => 0.8, 'td' => 0.6,
    ];
    private const array TAG_IMPORTANCE = [
        'article' => 1.5, 'main' => 1.4, 'section' => 1.3, 'p' => 1.2, 'h1' => 1.4, 'h2' => 1.3,
        'h3' => 1.2, 'div' => 0.7, 'span' => 0.6, 'pre' => 1.3, 'table' => 1.1,
    ];
    private const array EXCLUDED = ['nav', 'aside', 'form', 'iframe', 'noscript', 'script', 'style', 'dialog'];
    private const array INLINE = ['a' => 1, 'abbr' => 1, 'b' => 1, 'bdi' => 1, 'bdo' => 1, 'cite' => 1, 'code' => 1,
        'data' => 1, 'del' => 1, 'dfn' => 1, 'em' => 1, 'i' => 1, 'ins' => 1, 'kbd' => 1, 'mark' => 1, 'q' => 1,
        'ruby' => 1, 's' => 1, 'samp' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'sub' => 1, 'sup' => 1,
        'time' => 1, 'u' => 1, 'var' => 1, 'br' => 1, 'img' => 1];
    private const string NEGATIVE = '/(?:^|[\s_-])(nav|navbar|menu|footer|header|sidebar|side-bar|widget|ads?|advert|advertisement|banner|sponsor|promo|comment|comments|social|share|sharing|related|recommend|breadcrumbs?|cookie|consent|popup|modal|newsletter|subscribe|signup|login|toolbar|pagination|pager|skip|masthead|tags?|meta-?nav|outbrain|taboola)(?:$|[\s_-])/i';
    private const string POSITIVE = '/(?:^|[\s_-])(article|content|main|post|entry|story|body|text|prose|markdown|blog|documentation|docs?)(?:$|[\s_-])/i';

    private ?Stats $stats = null;

    /**
     * @param list<string> $preserveTags
     * @param list<string> $preserveClasses
     */
    public function __construct(
        private readonly float $threshold = 0.48,
        private readonly bool $dynamic = false,
        private readonly ?int $minWords = null,
        private readonly array $preserveTags = [],
        private readonly array $preserveClasses = [],
    ) {
    }

    public function apply(Element $root, Page $page): Element
    {
        foreach (iterator_to_array($root->querySelectorAll(implode(',', self::EXCLUDED)), false) as $el) {
            $el->remove();
        }
        foreach (iterator_to_array($root->querySelectorAll('header, footer'), false) as $el) {
            if ($el->closest('article, main, [role="main"]') === null) {
                $el->remove();
            }
        }
        $this->stats = new Stats($root);
        for ($c = $root->firstElementChild; $c !== null; $c = $next) {
            $next = $c->nextElementSibling;
            $this->prune($c);
        }
        $this->stats = null;
        return $root;
    }

    private function prune(Element $node): void
    {
        if ($this->preserved($node)) {
            return;
        }
        if ($this->stats === null) {
            return;
        }
        [$text, $linkText, $markup, $words] = $this->stats->of($node);
        if ($text === 0 && $node->querySelector('img, picture, video, pre, table') === null) {
            $node->remove();
            return;
        }
        $score = $this->score($node, $text, $linkText, $markup, $words);
        $threshold = $this->dynamic ? $this->dynamicThreshold($node, $text, $linkText, $markup) : $this->threshold;
        if ($score < $threshold) {
            $node->remove();
            return;
        }
        $hasDirectText = false;
        for ($c = $node->firstChild; $c !== null; $c = $c->nextSibling) {
            if ($c instanceof Text && trim($c->data) !== '') {
                $hasDirectText = true;
                break;
            }
        }
        for ($c = $node->firstElementChild; $c !== null; $c = $next) {
            $next = $c->nextElementSibling;
            if ($hasDirectText && isset(self::INLINE[$c->localName])) {
                continue;
            }
            if ($c->localName === 'pre' || $c->localName === 'table' || $c->localName === 'code') {
                continue; // atomic blocks: keep whole once their container survives
            }
            $this->prune($c);
        }
    }

    private function score(Element $node, int $text, int $linkText, int $markup, int $words): float
    {
        if ($this->minWords !== null && $words < $this->minWords) {
            return -1.0;
        }
        $textDensity = $markup > 0 ? $text / $markup : 0.0;
        $linkDensity = $text > 0 ? 1 - $linkText / $text : 0.0;
        $tagWeight = self::TAG_WEIGHT[$node->localName] ?? 0.5;
        $hint = (string) $node->getAttribute('class') . ' ' . (string) $node->getAttribute('id') . ' ' . (string) $node->getAttribute('role');
        $classId = 0.5;
        if (trim($hint) !== '') {
            if (preg_match(self::NEGATIVE, $hint) && !preg_match(self::POSITIVE, $hint)) {
                $classId = 0.0;
            } elseif (preg_match(self::POSITIVE, $hint)) {
                $classId = 1.0;
            }
        }
        $length = log($text + 1);
        return (0.4 * $textDensity + 0.2 * $linkDensity + 0.2 * $tagWeight + 0.1 * $classId + 0.1 * $length) / 1.0;
    }

    private function dynamicThreshold(Element $node, int $text, int $linkText, int $markup): float
    {
        $importance = self::TAG_IMPORTANCE[$node->localName] ?? 0.7;
        $threshold = $this->threshold;
        if ($importance > 1) {
            $threshold *= 0.8;
        }
        if ($markup > 0 && $text / $markup > 0.4) {
            $threshold *= 0.9;
        }
        if ($text > 0 && $linkText / $text > 0.6) {
            $threshold *= 1.2;
        }
        return $threshold;
    }

    private function preserved(Element $node): bool
    {
        if ($this->preserveTags !== [] && in_array($node->localName, $this->preserveTags, true)) {
            return true;
        }
        if ($this->preserveClasses !== []) {
            foreach ($this->preserveClasses as $class) {
                if ($node->classList->contains($class)) {
                    return true;
                }
            }
        }
        return false;
    }
}
