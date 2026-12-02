<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Hub;

use Pam\Crawl\Hub\AsCrawler;
use Pam\Crawl\Hub\Crawler;
use Pam\Crawl\Hub\Crawlers\ArticleCrawler;
use Pam\Crawl\Hub\Hub;
use PHPUnit\Framework\TestCase;

#[AsCrawler('echo', description: 'Returns its input')]
final class EchoCrawler implements Crawler
{
    public function run(string $url, array $options = []): array
    {
        return ['url' => $url, 'options' => $options];
    }
}

final class PlainThingCrawler implements Crawler
{
    public function run(string $url, array $options = []): array
    {
        return ['plain' => true];
    }
}

final class HubTest extends TestCase
{
    private const string ARTICLE = <<<'HTML'
<!doctype html><html lang="en"><head>
<title>Ignored &mdash; Site</title>
<meta property="og:title" content="OG title">
<meta property="og:site_name" content="Example News">
<meta name="description" content="Meta description">
<script type="application/ld+json">{"@context":"https://schema.org","@graph":[
 {"@type":"WebSite","name":"Example"},
 {"@type":["NewsArticle"],"headline":"Rivers &amp; lakes are rising","author":[{"@type":"Person","name":"Ana Souza"},{"@type":"Person","name":"Bo Li"}],
  "datePublished":"2026-03-01T08:00:00Z","dateModified":"2026-03-02T09:30:00+00:00","image":{"@type":"ImageObject","url":"https://example.com/r.jpg"},
  "publisher":{"@type":"Organization","name":"Example Daily"},"keywords":["water","climate"]}
]}</script>
</head><body>
<header><nav><a href="/">Home</a> <a href="/world">World</a></nav></header>
<main><article><h1>Rivers and lakes are rising</h1>
<p>Water levels across the region rose for the third week in a row, according to new measurements published on Monday by the national water agency.</p>
<p>Scientists said the change is linked to heavier spring rainfall and earlier snowmelt in the mountains, and warned that low-lying towns should prepare.</p>
<p>Local officials have opened two shelters and asked residents near the river banks to follow the evacuation guidance.</p>
</article></main>
<footer>© Example</footer></body></html>
HTML;

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : self::fail('expected a string');
    }

    protected function tearDown(): void
    {
        Hub::reset();
    }

    public function testDiscoversBuiltinsAndAttributedClasses(): void
    {
        self::assertContains('article', Hub::names());
        self::assertContains('echo', Hub::names());
        self::assertNotContains('plain_thing', Hub::names()); // no attribute: only via register()
        self::assertInstanceOf(ArticleCrawler::class, Hub::get('article'));
        self::assertNull(Hub::get('google_search'));
        self::assertSame(['url' => 'https://x.test', 'options' => ['a' => 1]], Hub::run('echo', 'https://x.test', ['a' => 1]));
        $all = Hub::all();
        self::assertSame('Returns its input', $all['echo']['description']);
        self::assertSame(EchoCrawler::class, $all['echo']['class']);
        self::assertContains('body', (array) $all['article']['meta']['output']);
    }

    public function testRegisterNamesAndErrors(): void
    {
        self::assertSame('plain_thing', Hub::register(PlainThingCrawler::class));
        self::assertSame(['plain' => true], Hub::get('plain_thing')?->run('u'));
        self::assertSame('custom', Hub::register(PlainThingCrawler::class, 'Custom'));
        self::assertNotNull(Hub::get('custom'));
        try {
            Hub::run('missing', 'u');
            self::fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('available: article', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        Hub::register(\stdClass::class);
    }

    public function testArticleFromJsonLdMetaAndBody(): void
    {
        $data = Hub::run('article', 'https://example.com/news/rivers', ['html' => self::ARTICLE]);
        self::assertSame('https://example.com/news/rivers', $data['url']);
        self::assertSame('Rivers & lakes are rising', $data['title']);
        self::assertSame(['Ana Souza', 'Bo Li'], $data['authors']);
        self::assertSame('Ana Souza, Bo Li', $data['author']);
        self::assertSame('2026-03-01T08:00:00+00:00', $data['published']);
        self::assertSame('2026-03-02T09:30:00+00:00', $data['modified']);
        self::assertSame('Meta description', $data['description']);
        self::assertSame('https://example.com/r.jpg', $data['image']);
        self::assertSame('Example Daily', $data['site_name']);
        self::assertSame('en', $data['language']);
        self::assertSame(['water', 'climate'], $data['keywords']);
        self::assertStringContainsString('Water levels across the region rose', self::str($data['body']));
        self::assertStringContainsString('evacuation guidance', self::str($data['body']));
        self::assertStringNotContainsString('World', self::str($data['body']));
        self::assertGreaterThan(50, $data['word_count']);
        self::assertSame(['title' => 'json-ld', 'author' => 'json-ld', 'published' => 'json-ld', 'modified' => 'json-ld', 'description' => 'meta',
            'image' => 'json-ld', 'site_name' => 'json-ld', 'body' => 'page'], $data['sources']);
    }

    public function testArticleFallsBackToMetaAndPage(): void
    {
        $html = '<html><head><title>Plain post</title><meta name="author" content="By Carla Dias"></head><body><article><h1>Plain post</h1>'
            . '<time datetime="2025-12-24">Dec 24</time><p>' . str_repeat('Some words about a quiet holiday morning in the city. ', 8) . '</p></article></body></html>';
        $data = (new ArticleCrawler())->run('https://example.org/p', ['html' => $html, 'text' => true]);
        self::assertSame('Plain post', $data['title']);
        self::assertSame('Carla Dias', $data['author']);
        self::assertSame('meta', ((array) $data['sources'])['author'] ?? null);
        self::assertSame('2025-12-24T00:00:00+00:00', $data['published']);
        self::assertSame('page', ((array) $data['sources'])['published'] ?? null);
        self::assertNull($data['modified']);
        self::assertStringNotContainsString('#', self::str($data['body']));
        self::assertStringContainsString('quiet holiday morning', self::str($data['body']));
    }
}
