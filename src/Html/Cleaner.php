<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Dom\Element;
use Pam\Crawl\Options;

/** Applies the content-selection options to a cloned subtree before Markdown generation. */
final class Cleaner
{

    public static function clean(Element $root, Options $o): Element
    {
        $selectors = ['script', 'style', 'noscript', 'template', 'link', 'meta'];
        foreach ($o->excludeTags as $tag) {
            $selectors[] = $tag;
        }
        if ($o->removeForms) {
            $selectors[] = 'form';
        }
        self::removeAll($root, implode(',', $selectors));
        if ($o->excludeSelector !== null && trim($o->excludeSelector) !== '') {
            self::removeAll($root, $o->excludeSelector);
        }

        if ($o->excludeExternalLinks || $o->excludeSocialLinks || $o->excludeDomains !== []) {
            $base = $root->ownerDocument->URL ?? '';
            $baseDomain = Url::domain($root->ownerDocument->documentURI ?? '');
            foreach (iterator_to_array($root->querySelectorAll('a[href]'), false) as $a) {
                $href = (string) $a->getAttribute('href');
                if (!preg_match('#^(https?:)?//#i', $href)) {
                    continue;
                }
                $domain = Url::domain(str_starts_with($href, '//') ? 'https:' . $href : $href);
                $drop = ($o->excludeExternalLinks && $baseDomain !== '' && $domain !== $baseDomain)
                    || ($o->excludeSocialLinks && Url::isSocial($href))
                    || self::inDomains($domain, $o->excludeDomains);
                if ($drop) {
                    $a->replaceWith(...iterator_to_array($a->childNodes, false));
                }
            }
            unset($base);
        }
        if ($o->excludeAllImages) {
            self::removeAll($root, 'img, picture, figure > svg');
        }
        if ($o->excludeInternalLinks) {
            $host = Url::host($root->ownerDocument->documentURI ?? '');
            foreach (iterator_to_array($root->querySelectorAll('a[href]'), false) as $a) {
                $href = (string) $a->getAttribute('href');
                if (!preg_match('#^(https?:)?//#i', $href) || Url::host(str_starts_with($href, '//') ? 'https:' . $href : $href) === $host) {
                    $a->replaceWith(...iterator_to_array($a->childNodes, false));
                }
            }
        }
        if ($o->onlyText) {
            foreach (iterator_to_array($root->querySelectorAll('b, i, u, span, del, ins, sub, sup, strong, em, code, kbd, var, s, q, abbr, cite, dfn, time, small, mark'), false) as $el) {
                if ($el->closest('pre') === null) {
                    $el->replaceWith(Dom::document($el)->createTextNode($el->textContent ?? ''));
                }
            }
        }
        if ($o->excludeExternalImages) {
            $baseDomain = Url::domain($root->ownerDocument->documentURI ?? '');
            foreach (iterator_to_array($root->querySelectorAll('img[src]'), false) as $img) {
                $src = (string) $img->getAttribute('src');
                if (preg_match('#^(https?:)?//#i', $src) && Url::domain(str_starts_with($src, '//') ? 'https:' . $src : $src) !== $baseDomain) {
                    $img->remove();
                }
            }
        }
        if ($o->wordThreshold > 1) {
            foreach (iterator_to_array($root->querySelectorAll('p, li, td, blockquote, dd, figcaption'), false) as $block) {
                $words = str_word_count($block->textContent ?? '');
                if ($words < $o->wordThreshold && $block->querySelector('img, pre, table') === null) {
                    $block->remove();
                }
            }
        }
        return $root;
    }

    /** crawl4ai remove_unwanted_attributes: keep only important (and optionally data-*) attributes. */
    public static function stripAttributes(\Dom\Element $root, Options $o): \Dom\Element
    {
        $keep = array_fill_keys($o->keepAttributes, true);
        foreach ([$root, ...iterator_to_array($root->querySelectorAll('*'), false)] as $el) {
            foreach (iterator_to_array($el->attributes, false) as $attr) {
                $name = $attr->name;
                if (!isset($keep[$name]) && !($o->keepDataAttributes && str_starts_with($name, 'data-'))) {
                    $el->removeAttribute($name);
                }
            }
        }
        return $root;
    }

    /** @param list<string> $domains */
    private static function inDomains(string $domain, array $domains): bool
    {
        foreach ($domains as $d) {
            $d = strtolower(ltrim($d, '.'));
            if ($domain === $d || str_ends_with($domain, '.' . $d)) {
                return true;
            }
        }
        return false;
    }

    private static function removeAll(Element $root, string $selector): void
    {
        try {
            $nodes = iterator_to_array($root->querySelectorAll($selector), false);
        } catch (\Throwable) {
            return; // invalid user selector: ignore rather than fail the crawl
        }
        foreach ($nodes as $node) {
            $node->remove();
        }
    }
}
