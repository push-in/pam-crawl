<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Adaptive;

use Pam\Crawl\Adaptive\AdaptiveCrawler;
use Pam\Crawl\Adaptive\Config;
use Pam\Crawl\Adaptive\Document;
use Pam\Crawl\Adaptive\State;
use Pam\Crawl\Adaptive\StatisticalStrategy;
use Pam\Crawl\Result\Link;
use Pam\Crawl\Seed\Head;
use Pam\Crawl\Seed\ScoredLink;
use PHPUnit\Framework\TestCase;

final class AdaptiveTest extends TestCase
{
    private function state(string $query): State
    {
        $state = new State($query);
        $docs = [new Document('https://x.com/1', 'apple banana cherry'), new Document('https://x.com/2', 'apple, banana: date!')];
        $state->knowledgeBase = $docs;
        (new StatisticalStrategy())->update($state, $docs);
        return $state;
    }

    public function testTokenizer(): void
    {
        self::assertSame(['hello', 'world', 'ação', 'x_y'], StatisticalStrategy::tokenize('Hello, WORLD! an ação x_y'));
    }

    public function testStatisticsMatchCrawl4aiFormulas(): void
    {
        $state = $this->state('cherry date');
        $s = new StatisticalStrategy();
        self::assertSame(['apple' => 2, 'banana' => 2, 'cherry' => 1, 'date' => 1], $state->termFrequencies);
        self::assertSame([3, 1], $state->newTermsHistory);

        $term = 0.5 * (1 + 0.5 * log(2) / log(3));
        self::assertEqualsWithDelta(sqrt($term), $s->coverage($state), 1e-12);
        self::assertEqualsWithDelta(0.5, $s->consistency($state), 1e-12);
        self::assertEqualsWithDelta(2 / 3, $s->saturation($state), 1e-12);
        self::assertEqualsWithDelta(0.4 * sqrt($term) + 0.3 * 0.5 + 0.3 * (2 / 3), $s->confidence($state), 1e-12);
        self::assertEqualsWithDelta(2 / 3, $state->metrics['saturation'], 1e-12);

        self::assertSame(1.0, $s->coverage($this->state('apple')), 'coverage is capped at 1');
        self::assertSame(0.0, $s->coverage($this->state('zebra')));
        self::assertSame(1.0, $s->consistency(new State('q')));
        self::assertSame(0.0, $s->confidence(new State('q')));
    }

    public function testLinkRankingAndStopCriteria(): void
    {
        $state = $this->state('cherry date');
        $s = new StatisticalStrategy();
        $contextual = new ScoredLink(new Link('https://x.com/ctx', 'whatever'), new Head('Title'), contextualScore: 0.8);
        $overlap = new ScoredLink(new Link('https://x.com/ov', 'cherry pie'));
        $done = new ScoredLink(new Link('https://x.com/1', 'cherry date'));
        $state->addPending($contextual);
        $state->addPending($overlap);
        $state->crawledUrls[State::key('https://x.com/1')] = true;
        $state->addPending($done);
        self::assertCount(2, $state->pendingLinks, 'crawled URLs never become pending');

        self::assertSame(0.8, $s->relevance($contextual, $state));
        self::assertSame(0.5, $s->relevance($overlap, $state));
        // "whatever" and "title" are both unseen terms
        self::assertSame(1.0, $s->novelty($contextual, $state));
        self::assertSame(0.5, $s->novelty($overlap, $state), '"cherry" known, "pie" new');

        $ranked = $s->rankLinks($state);
        self::assertSame('https://x.com/ctx', $ranked[0][0]->url);
        self::assertEqualsWithDelta(0.5 * 0.8 + 0.3 * 1.0 + 0.2, $ranked[0][1], 1e-12);
        self::assertEqualsWithDelta(0.5 * 0.5 + 0.3 * 0.5 + 0.2, $ranked[1][1], 1e-12);

        $config = new Config();
        $state->metrics = ['confidence' => 0.5, 'saturation' => 0.1];
        self::assertFalse($s->shouldStop($state, $config));
        $state->metrics['confidence'] = 0.71;
        self::assertTrue($s->shouldStop($state, $config));
        $state->metrics = ['confidence' => 0.1, 'saturation' => 0.85];
        self::assertTrue($s->shouldStop($state, $config));
        $state->metrics = [];
        $state->pendingLinks = [];
        self::assertTrue($s->shouldStop($state, $config));
    }

    public function testExportImportStateAndRelevantContent(): void
    {
        $dir = sys_get_temp_dir() . '/pam-adaptive-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $file = $dir . '/kb.jsonl';
            file_put_contents($file, implode("\n", [
                json_encode(['url' => 'https://x.com/a', 'content' => 'Task cancellation with timeouts in asyncio', 'query' => 'task cancellation timeout']),
                json_encode(['url' => 'https://x.com/b', 'content' => 'Queues and streams', 'query' => 'task cancellation timeout']),
                '',
            ]));
            $crawler = new AdaptiveCrawler();
            self::assertSame(2, $crawler->importKnowledgeBase($file));
            self::assertSame('task cancellation timeout', $crawler->state()?->query);
            self::assertSame(2, $crawler->coverageStats()['pages_crawled']);
            self::assertGreaterThan(0.0, $crawler->confidence());
            self::assertSame($crawler->confidence() >= 0.7, $crawler->isSufficient());

            $top = $crawler->relevantContent(1);
            self::assertCount(1, $top);
            self::assertSame('https://x.com/a', $top[0]['url']);
            self::assertGreaterThan(0.0, $top[0]['score']);

            self::assertSame(2, $crawler->exportKnowledgeBase($dir . '/out/kb.jsonl'));
            $line = json_decode((string) strtok((string) file_get_contents($dir . '/out/kb.jsonl'), "\n"), true);
            self::assertSame(1, $line['crawl_metadata']['crawl_order']);
            self::assertSame('task cancellation timeout', $line['query']);

            $state = $crawler->state();
            $state->addPending(new ScoredLink(new Link('https://x.com/c', 'C'), contextualScore: 0.3));
            $state->save($dir . '/state.json');
            $loaded = State::load($dir . '/state.json');
            self::assertSame($state->termFrequencies, $loaded->termFrequencies);
            self::assertSame($state->newTermsHistory, $loaded->newTermsHistory);
            self::assertCount(1, $loaded->pendingLinks);
            self::assertCount(2, $loaded->knowledgeBase);
        } finally {
            foreach (array_merge(glob($dir . '/out/*') ?: [], glob($dir . '/*.*') ?: []) as $f) {
                unlink($f);
            }
            @rmdir($dir . '/out');
            rmdir($dir);
        }
    }

    public function testConfigValidation(): void
    {
        (new Config())->validate();
        $this->expectException(\InvalidArgumentException::class);
        new AdaptiveCrawler(new Config(coverageWeight: 0.9));
    }
}
