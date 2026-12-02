<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Core;

use Pam\Crawl\Crawl;
use Pam\Crawl\Crawler;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Page;
use Pam\Crawl\Parallel\Pool;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;

final class ParallelTest extends TestCase
{
    #[RequiresFunction('pcntl_fork')]
    public function testPoolDistributesBatchesAndStreamsResults(): void
    {
        $work = static function (array $batch): \Generator {
            foreach ($batch as $n) {
                yield [$n, $n * $n, getmypid()];
            }
        };
        $results = iterator_to_array(Pool::map(range(1, 200), $work, 3, 16), false);
        self::assertCount(200, $results);
        $squares = array_column($results, 1, 0);
        ksort($squares);
        self::assertSame(array_map(static fn ($n) => $n * $n, range(1, 200)), array_values($squares));
        self::assertGreaterThan(1, count(array_unique(array_column($results, 2))), 'work ran in more than one process');
        self::assertNotContains(getmypid(), array_column($results, 2));
    }

    public function testPoolFallsBackInlineWithOneWorker(): void
    {
        $results = iterator_to_array(Pool::map([1, 2, 3], static fn (array $b): \Generator => yield from array_map(static fn ($n) => $n + 1, $b), 1), false);
        self::assertSame([2, 3, 4], $results);
    }

    #[RequiresFunction('pcntl_fork')]
    public function testCrawlerMapAcrossWorkers(): void
    {
        $requests = [];
        for ($i = 0; $i < 30; ++$i) {
            $requests[] = new Request('raw:<h1>Doc ' . $i . '</h1><p>Body text number ' . $i . '.</p>', meta: ['baseUrl' => 'https://example.com/' . $i]);
        }
        $titles = iterator_to_array((new Crawler($requests))->workers(3)->map(static fn (Page $p): string => $p->content->raw, batch: 4), false);
        self::assertCount(30, $titles);
        sort($titles);
        self::assertStringStartsWith('# Doc 0', $titles[0]);
    }

    public function testWorkersSurviveOtherBuilderCalls(): void
    {
        $crawler = Crawl::urls(['raw:<p>x</p>'])->workers(4)->concurrency(2)->timeout(5);
        $results = iterator_to_array($crawler->map(static fn (Page $p): bool => $p->ok), false);
        self::assertSame([true], $results);
    }
}
