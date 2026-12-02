<?php

declare(strict_types=1);

namespace Pam\Crawl\Hub\Crawlers;

use Pam\Crawl\Crawl;
use Pam\Crawl\Hub\AsCrawler;
use Pam\Crawl\Hub\Crawler;
use Pam\Crawl\Page;

/**
 * Generic article / blog post reader: title, authors, dates, description, image and the
 * main content as Markdown, from schema.org JSON-LD first, then OpenGraph / meta tags,
 * then the page itself. Works on any publicly reachable article; respects robots.txt.
 *
 *   Hub::get('article')->run('https://blog.example.com/post');
 *   Hub::get('article')->run('https://example.com/a', ['html' => $html]); // HTML you already have
 *
 * Options: html (string, skip fetching), text (bool, plain text body instead of Markdown),
 * timeout (seconds), respectRobots (bool, default true).
 */
#[AsCrawler('article', description: 'Article metadata (title, authors, dates, image) and main content as Markdown from JSON-LD, meta tags and the page body', version: '1.0.0', meta: [
    'output' => ['url', 'title', 'author', 'authors', 'published', 'modified', 'description', 'image', 'site_name', 'language', 'keywords', 'body', 'word_count', 'sources'],
])]
final class ArticleCrawler implements Crawler
{
    private const array TYPES = ['article', 'newsarticle', 'blogposting', 'report', 'scholarlyarticle', 'techarticle', 'liveblogposting', 'opinionnewsarticle', 'analysisnewsarticle', 'reportagenewsarticle', 'socialmediaposting'];

    public function run(string $url, array $options = []): array
    {
        $html = $options['html'] ?? null;
        if (is_string($html) && $html !== '') {
            $crawler = Crawl::html($html, $url);
        } else {
            $crawler = Crawl::url($url)->respectRobots(($options['respectRobots'] ?? true) !== false);
            $timeout = $options['timeout'] ?? null;
            if (is_int($timeout) || is_float($timeout)) {
                $crawler = $crawler->timeout((float) $timeout);
            }
        }
        $page = $crawler->get();
        if (!$page->ok && !is_string($html)) {
            throw new \RuntimeException('Could not fetch ' . $url . ': ' . ($page->error ?? 'HTTP ' . $page->status));
        }
        return self::fromPage($page, $url, !empty($options['text']));
    }

    /** @return array<string, mixed> */
    public static function fromPage(Page $page, ?string $url = null, bool $text = false): array
    {
        $ld = self::articleNode($page->jsonLd);
        $meta = $page->meta;
        $sources = [];
        $pick = static function (string $field, array $candidates) use (&$sources): ?string {
            foreach ($candidates as $source => $value) {
                $value = is_string($value) ? trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5)) : '';
                if ($value !== '') {
                    $sources[$field] = $source;
                    return $value;
                }
            }
            return null;
        };

        $title = $pick('title', ['json-ld' => self::str($ld['headline'] ?? null) ?: self::str($ld['name'] ?? null), 'og' => $meta->og['title'] ?? null,
            'meta' => $meta->title, 'h1' => self::firstText($page, 'h1')]);

        $authors = self::people($ld['author'] ?? null);
        if ($authors !== []) {
            $sources['author'] = 'json-ld';
        } else {
            foreach (['meta' => [$meta->author, $meta->all['article:author'] ?? null], 'page' => [self::firstText($page, '[itemprop="author"] [itemprop="name"], [itemprop="author"], [rel="author"], .byline .author, .author-name, .author')]] as $source => $values) {
                foreach ($values as $value) {
                    if (is_string($value) && trim($value) !== '' && !preg_match('#^https?://#', trim($value))) {
                        $authors = [trim((string) preg_replace('/^by\s+/i', '', trim($value)))];
                        $sources['author'] = $source;
                        break 2;
                    }
                }
            }
        }

        $time = $page->first('time[datetime]');
        $published = $pick('published', ['json-ld' => self::str($ld['datePublished'] ?? null), 'meta' => $meta->published,
            'page' => $time?->getAttribute('datetime')]);
        $modified = $pick('modified', ['json-ld' => self::str($ld['dateModified'] ?? null), 'meta' => $meta->modified]);
        $description = $pick('description', ['json-ld' => self::str($ld['description'] ?? null), 'og' => $meta->og['description'] ?? null, 'meta' => $meta->description]);
        $image = $pick('image', ['json-ld' => self::image($ld['image'] ?? null), 'og' => $meta->image]);
        $site = $pick('site_name', ['json-ld' => self::str(is_array($ld['publisher'] ?? null) ? ($ld['publisher']['name'] ?? null) : null), 'og' => $meta->siteName]);
        $keywords = $ld['keywords'] ?? $meta->keywords;
        $keywords = is_array($keywords) ? array_map(self::str(...), $keywords) : explode(',', self::str($keywords));

        $body = $text ? self::plain($page->content->raw) : trim($page->content->raw);
        $articleBody = self::str($ld['articleBody'] ?? null);
        if (mb_strlen($articleBody) > mb_strlen($body) * 1.5) {
            $body = trim($articleBody);
            $sources['body'] = 'json-ld';
        } else {
            $sources['body'] = 'page';
        }

        return [
            'url' => $url ?? $page->finalUrl,
            'title' => $title,
            'author' => $authors === [] ? null : implode(', ', $authors),
            'authors' => $authors,
            'published' => self::iso($published),
            'modified' => self::iso($modified),
            'description' => $description,
            'image' => $image,
            'site_name' => $site,
            'language' => $meta->lang !== '' ? $meta->lang : null,
            'keywords' => array_values(array_filter(array_map('trim', $keywords), static fn (string $k): bool => $k !== '')),
            'body' => $body,
            'word_count' => count(preg_split('/\s+/u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            'sources' => $sources,
        ];
    }

    /**
     * @param list<array<mixed>> $nodes
     * @return array<mixed>
     */
    private static function articleNode(array $nodes): array
    {
        foreach ($nodes as $node) {
            foreach ((array) ($node['@type'] ?? []) as $type) {
                if (is_string($type) && in_array(strtolower($type), self::TYPES, true)) {
                    return $node;
                }
            }
        }
        foreach ($nodes as $node) {
            $main = $node['mainEntity'] ?? null;
            if (is_array($main) && in_array(strtolower(self::str($main['@type'] ?? '')), self::TYPES, true)) {
                return $main;
            }
        }
        return [];
    }

    /** @return list<string> */
    private static function people(mixed $value): array
    {
        if (is_string($value)) {
            return trim($value) === '' ? [] : [trim($value)];
        }
        if (!is_array($value)) {
            return [];
        }
        if (isset($value['name'])) {
            return self::people($value['name']);
        }
        $out = [];
        foreach ($value as $item) {
            foreach (self::people($item) as $name) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    private static function image(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            return isset($value['url']) ? self::str($value['url']) : (array_is_list($value) ? self::image($value[0] ?? null) : null);
        }
        return null;
    }

    /** Markdown to plain text: links/images to their text, block and inline markers removed, whitespace collapsed. */
    private static function plain(string $markdown): string
    {
        $text = (string) preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/', '/^\s{0,3}(#{1,6}|>|[-*+]|\d+\.)\s+/m', '/(\*\*|__|`+|~~)/'], ['$1', '', ''], $markdown);
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
    }

    private static function firstText(Page $page, string $selector): ?string
    {
        $text = $page->first($selector)?->textContent;
        return $text === null ? null : trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function iso(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        } catch (\Exception) {
            return $date;
        }
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
