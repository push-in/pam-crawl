<?php

declare(strict_types=1);

namespace Pam\Crawl\Markdown;

use Dom\Element;

/** @internal */
final class Tables
{
    /**
     * Rows of a table without descending into nested tables.
     * @return \Generator<int, list<Element>>
     */
    public static function rows(Element $table): \Generator
    {
        foreach (self::rowElements($table) as $tr) {
            $cells = [];
            for ($c = $tr->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
                if ($c->localName === 'td' || $c->localName === 'th') {
                    $cells[] = $c;
                }
            }
            yield $cells;
        }
    }

    /** @return list<Element> */
    private static function rowElements(Element $table): array
    {
        $rows = [];
        for ($child = $table->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            $name = $child->localName;
            if ($name === 'tr') {
                $rows[] = $child;
            } elseif ($name === 'thead' || $name === 'tbody' || $name === 'tfoot') {
                for ($tr = $child->firstElementChild; $tr !== null; $tr = $tr->nextElementSibling) {
                    if ($tr->localName === 'tr') {
                        $rows[] = $tr;
                    }
                }
            }
        }
        return $rows;
    }
}
