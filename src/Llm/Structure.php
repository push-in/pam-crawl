<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * Layout fingerprint of a page: tag/class skeleton with digits stripped and repeated
 * siblings merged, so two listing pages of the same template (different items,
 * different counts) hash the same. Used to key learned schemas.
 */
final class Structure
{
    public static function hash(HTMLDocument|string $html, int $maxDepth = 14): string
    {
        $doc = is_string($html) ? HTMLDocument::createFromString($html === '' ? '<html></html>' : $html, LIBXML_NOERROR) : $html;
        $root = $doc->body ?? $doc->documentElement;
        if ($root === null) {
            return hash('xxh128', '');
        }
        $budget = 20_000;
        return hash('xxh128', self::own($root) . '[' . self::serialize(self::shape($root, 0, $maxDepth, $budget)) . ']');
    }

    /**
     * Children grouped by their own signature; same-signature siblings are merged
     * (union of their subtrees), so item counts and optional parts don't matter.
     * @return array<string, array<string, mixed>>
     */
    private static function shape(Element $el, int $depth, int $maxDepth, int &$budget): array
    {
        static $skip = ['script' => 1, 'style' => 1, 'noscript' => 1, 'template' => 1, 'svg' => 1, 'link' => 1, 'meta' => 1, 'br' => 1];
        $out = [];
        for ($c = $el->firstElementChild; $c !== null; $c = $c->nextElementSibling) {
            if (isset($skip[$c->localName])) {
                continue;
            }
            $own = self::own($c);
            $sub = $depth + 1 < $maxDepth && --$budget > 0 ? self::shape($c, $depth + 1, $maxDepth, $budget) : [];
            $out[$own] = isset($out[$own]) ? self::merge($out[$own], $sub) : $sub;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = isset($a[$k]) && is_array($a[$k]) && is_array($v) ? self::merge(Value::map($a[$k]), Value::map($v)) : $v;
        }
        return $a;
    }

    /** @param array<string, mixed> $shape */
    private static function serialize(array $shape): string
    {
        ksort($shape, SORT_STRING);
        $parts = [];
        foreach ($shape as $own => $children) {
            $parts[] = $own . (is_array($children) && $children !== [] ? '[' . self::serialize(Value::map($children)) . ']' : '');
        }
        return implode(',', $parts);
    }

    private static function own(Element $el): string
    {
        $classes = preg_split('/\s+/', strtolower(trim((string) $el->getAttribute('class'))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // drop generated/state classes: digits, "active"/"selected" toggles, CSS-in-JS hashes
        $classes = array_filter(
            array_map(static fn (string $c) => preg_replace('/\d+/', '', $c) ?? $c, $classes),
            static fn (string $c) => strlen($c) > 1 && !preg_match('/^(active|selected|current|open|show|hidden|is-|has-|js-|ng-|css-|sc-|jsx-|svelte-)/', $c),
        );
        $classes = array_unique($classes);
        sort($classes);
        return $el->localName . ($classes !== [] ? '.' . implode('.', $classes) : '');
    }
}
