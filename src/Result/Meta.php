<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

use Dom\HTMLDocument;
use Pam\Crawl\Html\Url;

/** Page metadata: <title>, meta tags, OpenGraph, Twitter, canonical, feeds, hreflang. */
final readonly class Meta implements \JsonSerializable
{
    /**
     * @param array<string, string> $og
     * @param array<string, string> $twitter
     * @param list<string> $feeds
     * @param array<string, string> $alternates hreflang => url
     * @param array<string, string> $all every name/property meta tag
     */
    public function __construct(
        public string $title = '',
        public string $description = '',
        public string $keywords = '',
        public string $author = '',
        public string $canonical = '',
        public string $lang = '',
        public string $robots = '',
        public string $image = '',
        public string $favicon = '',
        public string $published = '',
        public string $modified = '',
        public string $siteName = '',
        public string $type = '',
        public array $og = [],
        public array $twitter = [],
        public array $feeds = [],
        public array $alternates = [],
        public array $all = [],
    ) {
    }

    public static function fromDocument(HTMLDocument $doc, string $baseUrl): self
    {
        $all = [];
        $og = [];
        $twitter = [];
        foreach ($doc->querySelectorAll('meta') as $meta) {
            $key = strtolower(trim((string) ($meta->getAttribute('property') ?? $meta->getAttribute('name') ?? $meta->getAttribute('itemprop') ?? $meta->getAttribute('http-equiv') ?? '')));
            $content = trim((string) $meta->getAttribute('content'));
            if ($key === '' || $content === '') {
                continue;
            }
            $all[$key] ??= $content;
            if (str_starts_with($key, 'og:')) {
                $og[substr($key, 3)] ??= $content;
            } elseif (str_starts_with($key, 'twitter:')) {
                $twitter[substr($key, 8)] ??= $content;
            }
        }
        $feeds = [];
        $alternates = [];
        $canonical = '';
        $favicon = '';
        foreach ($doc->querySelectorAll('link[rel][href]') as $link) {
            $rel = strtolower((string) $link->getAttribute('rel'));
            $href = Url::resolve($baseUrl, (string) $link->getAttribute('href'));
            $type = strtolower((string) $link->getAttribute('type'));
            if ($rel === 'canonical' && $canonical === '') {
                $canonical = $href;
            } elseif (str_contains($rel, 'icon') && $favicon === '') {
                $favicon = $href;
            } elseif ($rel === 'alternate' && (str_contains($type, 'rss') || str_contains($type, 'atom'))) {
                $feeds[] = $href;
            } elseif ($rel === 'alternate' && ($lang = $link->getAttribute('hreflang')) !== null) {
                $alternates[strtolower($lang)] = $href;
            }
        }
        $title = trim(preg_replace('/\s+/', ' ', $doc->title) ?? '');
        $pick = static function (string ...$keys) use ($all): string {
            foreach ($keys as $key) {
                if (($all[$key] ?? '') !== '') {
                    return $all[$key];
                }
            }
            return '';
        };
        $image = $pick('og:image', 'og:image:url', 'twitter:image', 'twitter:image:src');

        return new self(
            title: $title !== '' ? $title : $pick('og:title', 'twitter:title'),
            description: $pick('description', 'og:description', 'twitter:description'),
            keywords: $pick('keywords', 'news_keywords'),
            author: $pick('author', 'article:author', 'byl', 'dc.creator', 'parsely-author'),
            canonical: $canonical !== '' ? $canonical : $pick('og:url'),
            lang: strtolower((string) ($doc->documentElement?->getAttribute('lang') ?? $pick('content-language', 'og:locale'))),
            robots: $pick('robots', 'googlebot'),
            image: $image !== '' ? Url::resolve($baseUrl, $image) : '',
            favicon: $favicon !== '' ? $favicon : Url::resolve($baseUrl, '/favicon.ico'),
            published: $pick('article:published_time', 'datepublished', 'date', 'pubdate', 'publishdate', 'dc.date', 'sailthru.date', 'parsely-pub-date'),
            modified: $pick('article:modified_time', 'og:updated_time', 'datemodified', 'last-modified'),
            siteName: $pick('og:site_name', 'application-name', 'twitter:site'),
            type: $pick('og:type'),
            og: $og,
            twitter: $twitter,
            feeds: array_values(array_unique($feeds)),
            alternates: $alternates,
            all: $all,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
