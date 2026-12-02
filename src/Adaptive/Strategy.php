<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Seed\ScoredLink;

/** crawl4ai CrawlStrategy: how an adaptive crawl scores knowledge, ranks links and stops. */
interface Strategy
{
    /** Called once per digest() before the first page (embedding: query expansion). */
    public function start(State $state, Config $config, bool $resumed): void;

    public function confidence(State $state, Config $config = new Config()): float;

    /** @return list<array{ScoredLink, float}> best first, attempted links skipped */
    public function rankLinks(State $state, Config $config = new Config()): array;

    public function shouldStop(State $state, Config $config = new Config()): bool;

    /** @param list<Document> $documents newly crawled pages (already in the knowledge base) */
    public function update(State $state, array $documents): void;

    /** Confidence reported after the crawl ends. */
    public function finish(State $state, Config $config): float;
}
