<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;

/** @internal Splits a subtree into block-level text chunks in document order. */
final class Chunks
{
    public const array BLOCK = ['p' => 1, 'li' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1,
        'pre' => 1, 'blockquote' => 1, 'td' => 1, 'th' => 1, 'dd' => 1, 'dt' => 1, 'figcaption' => 1, 'caption' => 1,
        'summary' => 1, 'table' => 1, 'tr' => 1];
    private const array CONTAINERS = ['div' => 1, 'section' => 1, 'article' => 1, 'main' => 1, 'body' => 1, 'ul' => 1,
        'ol' => 1, 'dl' => 1, 'header' => 1, 'footer' => 1, 'aside' => 1, 'figure' => 1, 'details' => 1, 'tbody' => 1,
        'thead' => 1, 'span' => 1, 'form' => 1, 'nav' => 1, 'center' => 1];

    /** @return list<Element> */
    public static function of(Element $root): array
    {
        $out = [];
        self::walk($root, $out);
        return $out;
    }

    /** @param list<Element> $out */
    private static function walk(Element $el, array &$out): void
    {
        $hasBlockChild = false;
        for ($c = $el->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
            if (isset(self::BLOCK[$c->localName]) || isset(self::CONTAINERS[$c->localName])) {
                $hasBlockChild = true;
                break;
            }
        }
        $tag = $el->localName;
        $leaf = isset(self::BLOCK[$tag]) && $tag !== 'table' && $tag !== 'tr' && ($tag === 'pre' || !$hasBlockChild || $tag === 'li' && !self::hasNestedList($el));
        if ($leaf || (!$hasBlockChild && trim($el->textContent ?? '') !== '')) {
            if (trim($el->textContent ?? '') !== '') {
                $out[] = $el;
            }
            return;
        }
        for ($c = $el->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
            self::walk($c, $out);
        }
    }

    private static function hasNestedList(Element $li): bool
    {
        return $li->querySelector('ul, ol, p, div > p') !== null;
    }
}
