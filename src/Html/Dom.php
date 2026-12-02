<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Dom\Element;

/** PHP 8.4/8.5 portability helpers for the HTML5 DOM. */
final class Dom
{
    public static function outerHtml(Element $element): string
    {
        return $element->outerHTML;
    }

    /** Deep (or shallow) copy of an element, typed as an element. */
    public static function cloneElement(Element $element, bool $deep = true): Element
    {
        $clone = $element->cloneNode($deep);
        if (!$clone instanceof Element) {
            throw new \LogicException('Cloning an element did not yield an element.');
        }
        return $clone;
    }

    /** The owner document of a node (a document is its own owner). */
    public static function document(\Dom\Node $node): \Dom\Document
    {
        $doc = $node instanceof \Dom\Document ? $node : $node->ownerDocument;
        if ($doc === null) {
            throw new \LogicException('Node has no owner document.');
        }
        return $doc;
    }
}
