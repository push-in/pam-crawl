<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Seed;

use Pam\Crawl\Seed\Head;
use PHPUnit\Framework\TestCase;

final class HeadTest extends TestCase
{
    private const string HEAD = <<<'HTML'
        <!doctype html><html lang="pt-BR"><head>
        <meta charset="UTF-8">
        <title> Pricing Plans </title>
        <meta name="Description" content="Simple prices for teams">
        <meta property="og:title" content="Pricing">
        <meta property="og:image" content="https://x.com/i.png">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <meta name="keywords" content="pricing, plans">
        <link rel="canonical" href="https://x.com/pricing">
        <link rel="alternate stylesheet" href="/alt.css" type="text/css">
        <link rel="alternate" hreflang="en" href="https://x.com/en/pricing">
        <script type="application/ld+json">{"@type":"Product","name":"Widget","description":"A widget"}</script>
        <script type="application/ld+json">{broken</script>
        </head>
        HTML;

    public function testParsesLikeCrawl4aiParseHead(): void
    {
        $head = Head::parse(self::HEAD);
        self::assertSame('Pricing Plans', $head->title);
        self::assertSame('utf-8', $head->charset);
        self::assertSame('pt-BR', $head->lang);
        self::assertSame('Simple prices for teams', $head->meta['description']);
        self::assertSame('IE=edge', $head->meta['x-ua-compatible']);
        self::assertSame('https://x.com/pricing', $head->canonical());
        self::assertCount(2, $head->links['alternate']);
        self::assertSame(['href' => '/alt.css', 'type' => 'text/css'], $head->links['stylesheet'][0]);
        self::assertSame('en', $head->links['alternate'][1]['hreflang']);
        self::assertCount(1, $head->jsonld, 'invalid JSON-LD is skipped');
        self::assertSame('Widget', $head->jsonld[0]['name']);
    }

    public function testFingerprintMatchesComputeHeadFingerprintSignals(): void
    {
        // title + description + og:title + og:image, lower-cased, joined by "|"
        $expected = hash('xxh64', 'pricing plans|simple prices for teams|pricing|https://x.com/i.png');
        self::assertSame($expected, Head::fingerprintOf(self::HEAD));
        self::assertSame($expected, Head::parse(self::HEAD)->fingerprint());
        self::assertSame('', Head::fingerprintOf('<head><meta name="robots" content="index"></head>'));
        self::assertSame('', Head::fingerprintOf(''));
        // attribute order content-before-name is recognised too
        self::assertSame(hash('xxh64', 'd'), Head::fingerprintOf('<meta content="D" name="description">'));
    }

    public function testFingerprintChangesWithContent(): void
    {
        self::assertNotSame(Head::fingerprintOf(self::HEAD), Head::fingerprintOf(str_replace('Pricing Plans', 'Pricing', self::HEAD)));
    }

    public function testTextContextAndRoundTrip(): void
    {
        $head = Head::parse(self::HEAD);
        self::assertSame('Pricing Plans Simple prices for teams pricing, plans Pricing Widget A widget', $head->textContext());
        $copy = Head::fromArray(json_decode(json_encode($head), true));
        self::assertEquals($head, $copy);
    }

    public function testTruncatedAndEmptyHeads(): void
    {
        $head = Head::parse('<html><head><title>Cut');
        self::assertSame('Cut', $head->title);
        self::assertTrue(Head::parse('')->isEmpty());
        self::assertNull(Head::parse('<html><head></head>')->title);
    }
}
