<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Dom\HTMLDocument;
use Pam\Crawl\Content\MainContentFilter;
use Pam\Crawl\Page;

/** Which representation of a page an extraction strategy reads (crawl4ai input_format). */
enum Input: string
{
    case Markdown = 'markdown';
    case FitMarkdown = 'fit_markdown';
    case Html = 'html';
    case CleanedHtml = 'cleaned_html';
    case FitHtml = 'fit_html';
    case Text = 'text';

    public static function of(self|string $input): self
    {
        return $input instanceof self ? $input : self::from(strtolower($input));
    }

    public function isHtml(): bool
    {
        return $this === self::Html || $this === self::CleanedHtml || $this === self::FitHtml;
    }

    public function read(Page $page): string
    {
        return match ($this) {
            self::Markdown => $page->markdown->raw,
            self::FitMarkdown => $page->content->raw,
            self::Html => $page->html,
            self::CleanedHtml => $page->cleanedHtml,
            self::FitHtml => self::fitHtml($page),
            self::Text => $page->text,
        };
    }

    /** Main-content HTML (crawl4ai fit_html): the cleaned page passed through MainContentFilter. */
    private static function fitHtml(Page $page): string
    {
        $cleaned = $page->cleanedHtml;
        if ($cleaned === '') {
            return '';
        }
        $doc = HTMLDocument::createFromString('<!doctype html><html><body>' . $cleaned . '</body></html>', LIBXML_NOERROR);
        $body = $doc->body;
        if ($body === null) {
            return $cleaned;
        }
        return \Pam\Crawl\Html\Dom::outerHtml((new MainContentFilter())->apply($body, $page));
    }
}
