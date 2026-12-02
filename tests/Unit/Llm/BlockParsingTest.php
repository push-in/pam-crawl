<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Completion;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\LlmExtraction;
use Pam\Crawl\Llm\TokenUsage;
use PHPUnit\Framework\TestCase;

final class BlockParsingTest extends TestCase
{
    public function testPerItemBlockTagsAreAllParsed(): void
    {
        $extraction = new LlmExtraction(new Config('ollama/test'), 'items', ['type' => 'object']);
        $text = "Here you go:\n<blocks>\n  <block>\n    {\"title\": \"A\", \"price\": 1.5}\n  </block>\n  <block>{\"title\": \"B\", \"price\": 2}</block>\n</blocks>";
        $items = $extraction->parse(new Completion($text, new TokenUsage()));
        self::assertSame(['A', 'B'], array_column($items, 'title'));
    }
}
