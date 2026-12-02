<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Seed;

use Pam\Crawl\Crawl;
use Pam\Crawl\Seed\LinkPreview;
use PHPUnit\Framework\TestCase;

final class LinkPreviewTest extends TestCase
{
    public function testIntrinsicScoreMatchesCrawl4ai(): void
    {
        $context = LinkPreview::pageContext('Getting started', '', '', 'https://docs.example.com/');
        self::assertTrue($context['is_docs_site']);
        // nav class 1.5 + /docs/ 2 + shallow 1 + https 0.5 + text 1 + 3 words 0.5 + overlap 2/3*2 + docs keyword 1
        $score = LinkPreview::intrinsicScore('Getting started guide', 'https://docs.example.com/docs/start', '', 'nav-link', '', $context);
        self::assertEqualsWithDelta(1.5 + 2 + 1 + 0.5 + 1 + 0.5 + 4 / 3 + 1, $score, 1e-9);

        // generic text, nofollow, tracking path, deep URL, plain http
        $bad = LinkPreview::intrinsicScore('here', 'http://x.com/a/b/c/d/track/e', '', '', 'nofollow', []);
        self::assertEqualsWithDelta(max(0.0, -0.5 - 1.5 - 0.5 + 1.0 - 1.0), $bad, 1e-9);

        self::assertSame(10.0, LinkPreview::intrinsicScore(str_repeat('api guide reference ', 3), 'https://x.com/docs/', 'Title here', 'main nav', 'next canonical', [
            'terms' => ['api' => true, 'guide' => true, 'reference' => true], 'is_docs_site' => true]));
    }

    public function testTotalScore(): void
    {
        self::assertSame(6.0, LinkPreview::totalScore(6.0, null, true));
        self::assertSame(6.0, LinkPreview::totalScore(6.0, 0.9, false));
        self::assertEqualsWithDelta(6.0 * 0.7 + 5.0 * 0.3, LinkPreview::totalScore(6.0, 0.5, true), 1e-12);
        self::assertEqualsWithDelta(6.0 * 0.7 + 10.0 * 0.3, LinkPreview::totalScore(6.0, 3.0, true), 1e-12);
    }

    public function testSelectsFiltersAndScoresWithoutFetchingNonsense(): void
    {
        $page = Crawl::html(<<<'HTML'
            <html><head><title>Docs home</title></head><body><h1>Async tasks</h1>
            <a class="nav" href="/login">Log in</a>
            <a href="/cart">Cart</a>
            <a href="https://other.com/x">Elsewhere</a>
            </body></html>
            HTML, 'https://docs.example.com/')->get();
        $links = LinkPreview::of($page)->query('async')->cache(false)->links();
        self::assertSame(['https://docs.example.com/login', 'https://docs.example.com/cart'], array_map(static fn ($l) => $l->url, $links));
        self::assertNull($links[0]->head, 'nonsense URLs are not fetched');
        self::assertNull($links[0]->contextualScore);
        self::assertSame($links[0]->intrinsicScore, $links[0]->totalScore);

        $external = LinkPreview::of($page)->internal(false)->external()->include('*other.com*')->filterNonsense(false)->maxLinks(0)->cache(false);
        self::assertSame([], LinkPreview::of($page)->internal(false)->exclude('*')->cache(false)->links());
        self::assertInstanceOf(LinkPreview::class, $external);
    }
}
