<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;
use Pam\Crawl\Html\Dom;
use Pam\Crawl\Page;
use Pam\Crawl\Text\Bm25;
use Pam\Crawl\Text\Tokenizer;

/**
 * crawl4ai BM25ContentFilter: keeps the blocks relevant to a query, in document
 * order. Improvements: multilingual tokenization with accent folding (en/pt/es
 * stop words), and each kept block carries its nearest heading so sections keep
 * their context.
 */
final class Bm25Filter implements Filter
{
    private const array PRIORITY = ['h1' => 5.0, 'h2' => 4.0, 'h3' => 3.0, 'title' => 4.0, 'strong' => 2.0, 'b' => 1.5,
        'em' => 1.5, 'blockquote' => 2.0, 'code' => 2.0, 'pre' => 1.5, 'th' => 1.5];

    public function __construct(
        private readonly ?string $query = null,
        private readonly float $threshold = 1.0,
        private readonly bool $stemming = true,
        private readonly bool $keepHeadings = true,
    ) {
    }

    public function apply(Element $root, Page $page): Element
    {
        $query = $this->query ?? self::pageQuery($page);
        $terms = Tokenizer::tokens($query, $this->stemming);
        $container = Dom::document($root)->createElement('div');
        if ($terms === []) {
            return $root;
        }
        $chunks = Chunks::of($root);
        if ($chunks === []) {
            return $container;
        }
        $docs = array_map(fn (Element $c): array => Tokenizer::tokens($c->textContent ?? '', $this->stemming), $chunks);
        $scores = (new Bm25($docs))->scores($terms);

        $seen = [];
        $lastHeading = null;
        $emittedHeading = null;
        foreach ($chunks as $i => $chunk) {
            $isHeading = (bool) preg_match('/^h[1-6]$/', $chunk->localName);
            $score = $scores[$i] * (self::PRIORITY[$chunk->localName] ?? 1.0);
            if ($score >= $this->threshold) {
                $text = trim(preg_replace('/\s+/u', ' ', $chunk->textContent ?? '') ?? '');
                if (isset($seen[$text])) {
                    continue;
                }
                $seen[$text] = true;
                if (!$isHeading && $this->keepHeadings && $lastHeading !== null && $emittedHeading !== $lastHeading) {
                    $container->appendChild($lastHeading->cloneNode(true));
                    $seen[trim($lastHeading->textContent ?? '')] = true;
                }
                $container->appendChild($chunk->cloneNode(true));
                if ($isHeading) {
                    $emittedHeading = $chunk;
                } else {
                    $emittedHeading = $lastHeading;
                }
            }
            if ($isHeading) {
                $lastHeading = $chunk;
            }
        }
        return $container;
    }

    /** crawl4ai extract_page_query: title + h1 + meta keywords/description. */
    public static function pageQuery(Page $page): string
    {
        $parts = [$page->meta->title, $page->first('h1')->textContent ?? '', $page->meta->keywords, $page->meta->description];
        $query = trim(implode(' ', $parts));
        if ($query === '') {
            foreach ($page->select('p') as $p) {
                $text = trim($p->textContent ?? '');
                if (mb_strlen($text) > 150) {
                    return mb_substr($text, 0, 150);
                }
            }
        }
        return $query;
    }
}
