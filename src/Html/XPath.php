<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * XPath over the HTML5 DOM. HTML elements live in the XHTML namespace, so plain
 * `//div` would match nothing; expressions are rewritten to `//h:div` once and memoized.
 */
final class XPath
{
    private const string NS = 'http://www.w3.org/1999/xhtml';
    private const array KEYWORDS = ['and' => 1, 'or' => 1, 'div' => 1, 'mod' => 1];

    /** @var array<string, string> */
    private static array $rewritten = [];
    /** @var \WeakMap<HTMLDocument, \Dom\XPath>|null */
    private static ?\WeakMap $engines = null;

    /** @return list<Node> */
    public static function query(Node $context, string $expression): array
    {
        $result = self::engine($context)->query(self::rewrite($expression), $context);
        return iterator_to_array($result, false);
    }

    public static function evaluate(Node $context, string $expression): mixed
    {
        return self::engine($context)->evaluate(self::rewrite($expression), $context);
    }

    public static function rewrite(string $expr): string
    {
        if (isset(self::$rewritten[$expr])) {
            return self::$rewritten[$expr];
        }
        if (count(self::$rewritten) > 2048) {
            self::$rewritten = [];
        }
        $out = '';
        $len = strlen($expr);
        $prev = '';
        for ($i = 0; $i < $len;) {
            $c = $expr[$i];
            if ($c === '"' || $c === "'") {
                $end = strpos($expr, $c, $i + 1);
                $end = $end === false ? $len - 1 : $end;
                $out .= substr($expr, $i, $end - $i + 1);
                $i = $end + 1;
                $prev = 'lit';
                continue;
            }
            if (preg_match('/\G[A-Za-z_][\w.-]*/', $expr, $m, 0, $i)) {
                $name = $m[0];
                $after = ltrim(substr($expr, $i + strlen($name), 3));
                $isFunction = str_starts_with($after, '(');
                $isAxis = str_starts_with($after, '::');
                $isPrefixed = str_starts_with($after, ':') && !$isAxis;
                $afterAttr = $prev === '@' || $prev === '$' || $prev === ':';
                $isOperator = isset(self::KEYWORDS[$name]) && $prev !== '/' && $prev !== '' && $prev !== '[' && $prev !== '(' && $prev !== '::';
                if (!$isFunction && !$isAxis && !$isPrefixed && !$afterAttr && !$isOperator && !in_array($name, ['node', 'text', 'comment'], true)) {
                    $out .= 'h:' . $name;
                } else {
                    $out .= $name;
                }
                $i += strlen($name);
                $prev = $isAxis ? 'axisname' : 'name';
                continue;
            }
            if ($c === ':' && ($expr[$i + 1] ?? '') === ':') {
                $out .= '::';
                $i += 2;
                $prev = '::';
                continue;
            }
            $out .= $c;
            if (!ctype_space($c)) {
                $prev = $c;
            }
            ++$i;
        }
        return self::$rewritten[$expr] = $out;
    }

    private static function engine(Node $context): \Dom\XPath
    {
        $doc = $context instanceof HTMLDocument ? $context : $context->ownerDocument;
        \assert($doc instanceof HTMLDocument);
        self::$engines ??= new \WeakMap();
        if (!isset(self::$engines[$doc])) {
            $xpath = new \Dom\XPath($doc);
            $xpath->registerNamespace('h', self::NS);
            self::$engines[$doc] = $xpath;
        }
        return self::$engines[$doc];
    }

    public static function text(Node $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', $node->textContent ?? '') ?? '');
    }

    public static function isXPath(string $selector): bool
    {
        return (bool) preg_match('#^\s*(\.?/|\(|ancestor|descendant|following|preceding|self::|//)#', $selector);
    }

    /** @return list<Element> elements matching a CSS selector or XPath expression */
    public static function select(Node $context, string $selector): array
    {
        if (self::isXPath($selector)) {
            return array_values(array_filter(self::query($context, $selector), static fn ($n) => $n instanceof Element));
        }
        if (!$context instanceof Element && !$context instanceof HTMLDocument) {
            return [];
        }
        return iterator_to_array($context->querySelectorAll($selector), false);
    }
}
