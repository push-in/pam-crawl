<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;
use Dom\Text;

/**
 * One bottom-up pass computing, for every element, visible text length, link
 * text length, approximate markup length and word count. Linear time; avoids
 * crawl4ai's per-node HTML re-serialization (quadratic on deep pages).
 */
final class Stats
{
    /**
     * SplObjectStorage holds strong references: DOM wrapper objects are recreated
     * when unreferenced, so a WeakMap would silently lose entries.
     * @var \SplObjectStorage<Element, array{int, int, int, int}> text, linkText, markup, words
     */
    private \SplObjectStorage $map;

    public function __construct(Element $root)
    {
        $this->map = new \SplObjectStorage();
        $this->visit($root, false);
    }

    /** @return array{int, int, int, int} */
    public function of(Element $el): array
    {
        return $this->map->offsetExists($el) ? $this->map[$el] : [0, 0, 0, 0];
    }

    /** @return array{int, int, int, int} */
    private function visit(Element $el, bool $inLink): array
    {
        $isLink = $el->localName === 'a';
        $text = 0;
        $link = 0;
        $words = 0;
        $markup = 5 + 2 * strlen($el->localName);
        foreach ($el->attributes as $attr) {
            $markup += strlen($attr->name) + strlen($attr->value) + 4;
        }
        for ($c = $el->firstChild; $c !== null; $c = $c->nextSibling) {
            if ($c instanceof Text) {
                $data = $c->data;
                $markup += strlen($data);
                $trimmed = trim($data);
                if ($trimmed !== '') {
                    $len = mb_strlen(preg_replace('/\s+/u', '', $trimmed) ?? $trimmed);
                    $text += $len;
                    $words += 1 + substr_count(preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed, ' ');
                    if ($inLink || $isLink) {
                        $link += $len;
                    }
                }
            } elseif ($c instanceof Element) {
                [$t, $l, $m, $w] = $this->visit($c, $inLink || $isLink);
                $text += $t;
                $link += $l;
                $markup += $m;
                $words += $w;
            }
        }
        return $this->map[$el] = [$text, $link, $markup, $words];
    }
}
