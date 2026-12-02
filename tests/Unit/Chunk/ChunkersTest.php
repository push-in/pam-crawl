<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Chunk;

use Pam\Crawl\Chunk\FixedLengthWord;
use Pam\Crawl\Chunk\Identity;
use Pam\Crawl\Chunk\Merge;
use Pam\Crawl\Chunk\OverlappingWindow;
use Pam\Crawl\Chunk\Regex;
use Pam\Crawl\Chunk\Sentence;
use Pam\Crawl\Chunk\SlidingWindow;
use Pam\Crawl\Chunk\TopicSegmentation;
use PHPUnit\Framework\TestCase;

final class ChunkersTest extends TestCase
{
    private static function words(int $n): string
    {
        return implode(' ', array_map(static fn ($i) => "w$i", range(1, $n)));
    }

    public function testIdentityAndRegex(): void
    {
        $this->assertSame(["a\n\nb"], (new Identity())->chunk("a\n\nb"));
        $this->assertSame(['a', 'b', 'c'], (new Regex())->chunk("a\n\nb\n\nc"));
        $this->assertSame(['a', 'b', 'c', 'd'], (new Regex(['\n\n', ';\s*']))->chunk("a; b\n\nc;d"));
        $this->assertSame(['x', 'y'], (new Regex(['/\|/']))->chunk('x|y'), 'delimited PCRE accepted');
    }

    public function testFixedSlidingOverlapping(): void
    {
        $fixed = (new FixedLengthWord(4))->chunk(self::words(10));
        $this->assertSame(['w1 w2 w3 w4', 'w5 w6 w7 w8', 'w9 w10'], $fixed);
        $this->assertSame(['w1 w2 w3 w4', 'w3 w4 w5 w6', 'w5 w6 w7 w8', 'w7 w8 w9 w10'], (new SlidingWindow(4, 2))->chunk(self::words(10)));
        $this->assertSame(['w1 w2 w3 w4', 'w4 w5 w6 w7', 'w6 w7 w8 w9'], (new SlidingWindow(4, 3))->chunk(self::words(9)), 'tail window added');
        $this->assertSame(['short text'], (new SlidingWindow(4, 2))->chunk('short text'));
        $this->assertSame(['w1 w2 w3 w4', 'w4 w5 w6 w7', 'w7 w8 w9 w10'], (new OverlappingWindow(4, 1))->chunk(self::words(10)));
        $this->assertCount(2, (new OverlappingWindow())->chunk(self::words(1500)));
    }

    public function testMergeChunksMatchesCrawl4ai(): void
    {
        // python: merge_chunks(["w1 .. w10", "w11 .. w20"], target_size=8, overlap=2, word_token_ratio=1.0)
        $merged = Merge::chunks([self::words(10), implode(' ', array_map(static fn ($i) => "w$i", range(11, 20)))], 8, 2, 1.0);
        $this->assertSame([
            'w1 w2 w3 w4 w5 w6 w7 w8',
            'w7 w8 w9 w10 w11 w12 w13 w14',
            'w13 w14 w15 w16 w17 w18 w19 w20',
        ], $merged);
        $this->assertSame([], Merge::chunks(['', '   '], 10));
        $this->assertSame(['a b c'], Merge::chunks(['a b', 'c'], 2048));
        // 1.3 rate: 3 slots are reserved but raw tokens fill only 2 (same as crawl4ai)
        $this->assertCount(2, Merge::chunks([self::words(20)], 10, 0));
    }

    public function testSentenceSplitter(): void
    {
        $text = "Dr. Smith arrived at 3.30 p.m. yesterday. He met Mr. J. R. Tolkien, e.g. the author! Did they talk? "
            . "\"Yes,\" she said. Prices rose 2.5% in the U.S. last year... Then it fell.\n\nNew paragraph without period\n\n"
            . "O Sr. Silva chegou. Ele saiu.";
        $this->assertSame([
            'Dr. Smith arrived at 3.30 p.m. yesterday.',
            'He met Mr. J. R. Tolkien, e.g. the author!',
            'Did they talk?',
            '"Yes," she said.',
            'Prices rose 2.5% in the U.S. last year...',
            'Then it fell.',
            'New paragraph without period',
            'O Sr. Silva chegou.',
            'Ele saiu.',
        ], (new Sentence())->chunk($text));
        $this->assertSame(['第一句。', '第二句！'], (new Sentence())->chunk('第一句。第二句！'));
    }

    public function testTopicSegmentationFindsShift(): void
    {
        $cats = [
            'Cats are small domestic felines. Cats purr, cats hunt mice, and cats sleep most of the day.',
            'Many cats enjoy climbing. A cat uses whiskers and claws; felines groom their fur daily.',
            'Kittens become adult cats quickly. Cat owners feed felines fish and provide scratching posts.',
        ];
        $rockets = [
            'Rockets burn propellant to produce thrust. Rocket engines expel exhaust through a nozzle.',
            'Orbital rockets need staging. Each rocket stage drops away once its propellant is spent.',
            'Engineers test rocket engines on stands, measuring thrust, nozzle pressure and propellant flow.',
        ];
        $segments = (new TopicSegmentation(blockTokens: 30, minSegmentTokens: 10))->chunk(implode("\n\n", [...$cats, ...$rockets]));
        $this->assertSame([implode("\n\n", $cats), implode("\n\n", $rockets)], $segments);
        $topics = (new TopicSegmentation(numKeywords: 1))->chunkWithTopics(implode("\n\n", $cats));
        $this->assertSame('cats', $topics[0][1][0]);
        $this->assertSame([], (new TopicSegmentation())->chunk('   '));
    }
}
