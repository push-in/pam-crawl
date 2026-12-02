<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Extract;

use Pam\Crawl\Extract\Input;
use Pam\Crawl\Extract\RegexExtractor;
use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Tests\Unit\Llm\Fake;
use PHPUnit\Framework\TestCase;

final class RegexExtractorTest extends TestCase
{
    private const string TEXT = "Contact: sales@acme.io or +1 (555) 123-4567. Site https://acme.io/path?x=1 at 192.168.0.1 "
        . "id 123e4567-e89b-42d3-a456-426614174000 costs \$19.99 or €5 (15% off) on 2024-03-15, 03/15/2024 at 14:30. "
        . "ZIP 94105-1234, UK SW1A 1AA, color #FF00aa, @pamcrawl #php-8 mac 00:1A:2b:3C:4d:5E IBAN DE89370400440532013000 "
        . "card 4111111111111111 ipv6 2001:0db8:85a3:0000:0000:8a2e:0370:7334 total 1,234,567.89";

    public function testAllBuiltInsWithCrawl4aiLabels(): void
    {
        $hits = (new RegexExtractor(RegexExtractor::ALL, input: 'text'))->extractString(self::TEXT, 'https://x.test');
        $by = [];
        foreach ($hits as $hit) {
            $by[$hit['label']][] = $hit['value'];
            $this->assertSame('https://x.test', $hit['url']);
            $this->assertSame($hit['value'], mb_substr(self::TEXT, $hit['span'][0], $hit['span'][1] - $hit['span'][0]));
        }
        $this->assertSame(array_keys(RegexExtractor::DEFAULT_PATTERNS), array_keys($by), 'every built-in fires, in crawl4ai order');
        $this->assertSame(['sales@acme.io'], $by['email']);
        $this->assertContains('https://acme.io/path?x=1', $by['url']);
        $this->assertContains('192.168.0.1', $by['ipv4']);
        $this->assertSame(['123e4567-e89b-42d3-a456-426614174000'], $by['uuid']);
        $this->assertSame(['$19.99', '€5'], $by['currency']);
        $this->assertSame(['15%'], $by['percentage']);
        $this->assertSame(['2024-03-15'], $by['date_iso']);
        $this->assertSame(['03/15/2024'], $by['date_us']);
        $this->assertContains('14:30', $by['time_24h']);
        $this->assertContains('94105-1234', $by['postal_us']);
        $this->assertContains('SW1A 1AA', $by['postal_uk']);
        $this->assertSame(['#FF00aa'], $by['html_color_hex']);
        $this->assertContains('@pamcrawl', $by['twitter_handle']);
        $this->assertContains('#php-8', $by['hashtag']);
        $this->assertSame(['00:1A:2b:3C:4d:5E'], $by['mac_addr']);
        $this->assertSame(['DE89370400440532013000'], $by['iban']);
        $this->assertSame(['4111111111111111'], $by['credit_card']);
        $this->assertSame(['2001:0db8:85a3:0000:0000:8a2e:0370:7334'], $by['ipv6'], 'IGNORECASE like crawl4ai');
        $this->assertContains('1,234,567.89', $by['number']);
    }

    public function testBitmaskCustomAndCharacterSpans(): void
    {
        $x = new RegexExtractor(RegexExtractor::EMAIL | RegexExtractor::PERCENTAGE, ['sku' => 'SKU-\d+', 'email' => '[a-z]+@ok\.com'], Input::Text);
        $this->assertSame(['email', 'percentage', 'sku'], array_keys($x->patterns));
        $hits = $x->extractString('ação SKU-42 zé@no.com joe@ok.com 5%');
        $this->assertSame([
            ['url' => '', 'label' => 'email', 'value' => 'joe@ok.com', 'span' => [22, 32]],
            ['url' => '', 'label' => 'percentage', 'value' => '5%', 'span' => [33, 35]],
            ['url' => '', 'label' => 'sku', 'value' => 'SKU-42', 'span' => [5, 11]],
        ], $hits);
        $this->assertSame([], (new RegexExtractor())->extractString('a@b.co'), 'NOTHING by default, like crawl4ai');
        $this->assertCount(2, (new RegexExtractor(custom: [['tag', '#\w+']]))->extractString('#a #b'));
    }

    public function testReadsFromPage(): void
    {
        $page = Fake::page('<html><body><p>Mail <a href="mailto:hi@shop.io">us</a> or call 555-123-4567</p></body></html>');
        $html = (new RegexExtractor(RegexExtractor::EMAIL, input: 'html'))->extract($page);
        $this->assertSame('hi@shop.io', $html[0]['value'], 'html input sees attributes');
        $text = (new RegexExtractor(RegexExtractor::PHONE_US, input: Input::Text))->extract($page);
        $this->assertSame('555-123-4567', $text[0]['value']);
        $this->assertSame('https://shop.example.com/list', $text[0]['url']);
    }

    public function testGeneratePatternWithFakeLlm(): void
    {
        $fake = new Fake([Fake::openai('{"price": "R\\$\\s?\\d+(?:,\\d{2})?"}')]);
        $patterns = RegexExtractor::generatePattern('price', '<span>R$ 12,50</span>', new Client(new Config('openai', 'k'), $fake), 'prices in BRL');
        $this->assertSame(['price' => 'R\$\s?\d+(?:,\d{2})?'], $patterns);
        $hits = (new RegexExtractor(custom: $patterns))->extractString('Total R$ 12,50 e R$7');
        $this->assertSame(['R$ 12,50', 'R$7'], array_column($hits, 'value'));
        $body = $fake->requests[0]->json();
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
        $this->assertStringContainsString('## Query' . "\n" . 'prices in BRL', $body['messages'][0]['content']);
    }

    public function testInvalidPatternThrowsAndSanitize(): void
    {
        $this->assertSame(['w' => '\bfoo\x0c'], RegexExtractor::sanitize(['w' => "\x08foo\x0c"]));
        $this->expectException(\InvalidArgumentException::class);
        new RegexExtractor(custom: ['bad' => '(unclosed']);
    }
}
