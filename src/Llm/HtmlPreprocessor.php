<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Dom\Comment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/** Shrinks HTML for LLM prompts while keeping its structure (port of crawl4ai preprocess_html_for_schema). */
final class HtmlPreprocessor
{
    private const array REMOVE = ['script', 'style', 'noscript', 'iframe', 'canvas', 'svg', 'video', 'audio', 'source', 'track', 'map', 'area', 'template', 'link', 'meta'];
    private const array KEEP_ATTRS = ['id' => 1, 'class' => 1, 'name' => 1, 'type' => 1, 'value' => 1];

    public static function forSchema(string $html, int $textThreshold = 100, int $attrValueThreshold = 200, int $maxSize = 100_000): string
    {
        try {
            // unwrap orphaned <noscript> content would need a browser; crawl4ai only does it for lazy images
            $doc = HTMLDocument::createFromString($html === '' ? '<html></html>' : $html, LIBXML_NOERROR);
        } catch (\Throwable) {
            return mb_substr($html, 0, $maxSize);
        }
        $root = $doc->documentElement;
        if ($root === null) {
            return '';
        }
        $doc->head?->remove();
        foreach (self::REMOVE as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag), false) as $el) {
                $el->remove();
            }
        }
        self::walk($root, $textThreshold, $attrValueThreshold);
        // drop duplicate elements: same tag + class + text (keep the first)
        $seen = [];
        foreach (iterator_to_array($doc->querySelectorAll('[class]'), false) as $el) {
            if ($el->parentNode === null || !$el->isConnected) {
                continue;
            }
            $class = (string) $el->getAttribute('class');
            if ($class === '') {
                continue;
            }
            $signature = $el->localName . "\0" . $class . "\0" . hash('xxh64', $el->textContent ?? '');
            if (isset($seen[$signature])) {
                $el->remove();
            } else {
                $seen[$signature] = true;
            }
        }
        $result = \Pam\Crawl\Html\Dom::outerHtml($root);
        return strlen($result) > $maxSize ? mb_strcut($result, 0, $maxSize) . '...' : $result;
    }

    private static function walk(Node $node, int $textThreshold, int $attrThreshold): void
    {
        $child = $node->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;
            if ($child instanceof Comment) {
                $child->remove();
            } elseif ($child instanceof Text) {
                $text = trim($child->data);
                if ($text === '' && $child->data !== '') {
                    $child->data = preg_match('/\n/', $child->data) ? "\n" : ' ';
                } elseif (mb_strlen($text) > $textThreshold) {
                    $child->data = mb_substr($text, 0, $textThreshold) . '...';
                }
            } elseif ($child instanceof Element) {
                foreach (iterator_to_array($child->attributes, false) as $attr) {
                    $name = $attr->name;
                    if (!isset(self::KEEP_ATTRS[$name]) && !str_starts_with($name, 'data-')) {
                        $child->removeAttribute($name);
                    } elseif (mb_strlen($attr->value) > $attrThreshold) {
                        $child->setAttribute($name, mb_substr($attr->value, 0, $attrThreshold) . '...');
                    }
                }
                self::walk($child, $textThreshold, $attrThreshold);
            }
            $child = $next;
        }
    }
}
