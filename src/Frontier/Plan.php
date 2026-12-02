<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

/** Deep-crawl settings (crawl4ai BFS/DFS/BestFirst DeepCrawlStrategy params). */
final readonly class Plan
{
    /**
     * @param list<UrlFilter> $filters
     */
    public function __construct(
        public int $maxDepth = 3,
        public int $maxPages = 1000,
        public Strategy $strategy = Strategy::BreadthFirst,
        public Scope $scope = Scope::Host,
        public array $filters = [],
        public ?Scorer $scorer = null,
        public float $scoreThreshold = -INF,
        public bool $sitemap = false,
        public bool $followNofollow = true,
        public bool $stripQuery = false,
    ) {
    }

    /** @param array<string, mixed> $changes constructor arguments by name */
    public function with(array $changes): self
    {
        return self::build(self::class, array_merge(get_object_vars($this), $changes));
    }

    /**
     * Named-argument construction from a merged array; still a strict-typed call
     * (wrong types and unknown names throw exactly like `new self(...$args)`).
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $args
     * @return T
     */
    private static function build(string $class, array $args): object
    {
        return new $class(...$args);
    }
}
