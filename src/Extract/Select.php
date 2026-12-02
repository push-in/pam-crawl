<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Dom\Attr;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Pam\Crawl\Html\XPath as X;

/**
 * @internal Node selection shared by Schema: CSS (with relative `> a`, `+ b`, `~ c`
 * emulated, since lexbor has no :scope) or XPath (auto-detected, made relative to the context).
 */
final class Select
{
    private static int $scopeSeq = 0;

    /** @return list<Node> */
    public static function all(Node $context, string $selector, bool $xpathMode = false): array
    {
        $selector = trim($selector);
        if ($selector === '') {
            return [];
        }
        if (self::isXPath($selector, $xpathMode)) {
            $expr = $selector;
            if (!$context instanceof HTMLDocument && str_starts_with($expr, '/')) {
                $expr = '.' . $expr;
            }
            $result = @X::query($context, $expr);
            return $result;
        }
        if ($selector === ':scope' && $context instanceof Element) {
            return [$context];
        }
        if ($context instanceof Element && (str_starts_with($selector, ':scope') || preg_match('/^[>+~]/', $selector))) {
            return self::scoped($context, preg_replace('/^:scope\s*/', '', $selector) ?? $selector);
        }
        if (!$context instanceof Element && !$context instanceof HTMLDocument) {
            return [];
        }
        return iterator_to_array($context->querySelectorAll($selector), false);
    }

    public static function first(Node $context, string $selector, bool $xpathMode = false): ?Node
    {
        return self::all($context, $selector, $xpathMode)[0] ?? null;
    }

    public static function isXPath(string $selector, bool $xpathMode = false): bool
    {
        if (X::isXPath($selector)) {
            return true;
        }
        // XPath schemas may use bare relative paths ("span/b", "@href", "text()")
        return $xpathMode
            && (str_contains($selector, '/') || str_starts_with($selector, '@') || preg_match('/\[@|\b[a-z-]+\(/', $selector) === 1)
            && preg_match('/(?<!:):(?!:)/', $selector) !== 1; // a lone ":" means a CSS pseudo-class
    }

    public static function text(Node $node): string
    {
        return match (true) {
            $node instanceof Attr => trim($node->value),
            $node instanceof Text => trim($node->data),
            default => X::text($node),
        };
    }

    public static function html(Node $node): string
    {
        return match (true) {
            $node instanceof Element => \Pam\Crawl\Html\Dom::outerHtml($node),
            $node instanceof Attr => $node->value,
            default => $node->textContent ?? '',
        };
    }

    /** Next following sibling matching a compound CSS selector (crawl4ai `source: "+ tr.subtext"`). */
    public static function nextSibling(Node $node, string $source): ?Element
    {
        $source = trim($source);
        if (!$node instanceof Element || !str_starts_with($source, '+')) {
            return null;
        }
        $selector = trim(substr($source, 1));
        for ($sib = $node->nextElementSibling; $sib !== null; $sib = $sib->nextElementSibling) {
            if ($selector === '' || $sib->matches($selector)) {
                return $sib;
            }
        }
        return null;
    }

    /** @return list<Node> */
    private static function scoped(Element $context, string $relative): array
    {
        $attr = 'data-pam-scope';
        $id = (string) ++self::$scopeSeq;
        $previous = $context->getAttribute($attr);
        $context->setAttribute($attr, $id);
        try {
            $doc = $context->ownerDocument;
            \assert($doc instanceof HTMLDocument);
            return iterator_to_array($doc->querySelectorAll('[' . $attr . '="' . $id . '"] ' . $relative), false);
        } finally {
            $previous === null ? $context->removeAttribute($attr) : $context->setAttribute($attr, $previous);
        }
    }
}
