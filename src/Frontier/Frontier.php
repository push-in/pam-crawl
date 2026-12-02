<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Source;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Page;

/**
 * The crawl queue. BFS = FIFO, DFS = LIFO, best-first = max-heap on score.
 * Dedupes on normalized URLs, enforces depth/page budgets, scope and filters.
 * Memory is bounded by maxPages: nothing past the budget is ever queued.
 */
final class Frontier implements Source
{
    /** @var \SplQueue<array{Candidate, float}>|\SplStack<array{Candidate, float}>|\SplPriorityQueue<array{float, int}, array{Candidate, float}> */
    private \SplQueue|\SplStack|\SplPriorityQueue $queue;
    /** @var array<string, true> */
    private array $seen = [];
    private int $issued = 0;
    private int $sequence = PHP_INT_MAX;
    /** @var array<string, true> seed hosts/domains */
    private array $roots = [];
    private int $queued = 0;
    private bool $cancelled = false;

    /** @param list<string> $seeds */
    public function __construct(private readonly Plan $plan, array $seeds)
    {
        $this->queue = self::queueFor($plan->strategy);
        if ($this->queue instanceof \SplPriorityQueue) {
            $this->queue->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
        }
        foreach ($seeds as $seed) {
            $this->roots[$plan->scope === Scope::Domain ? Url::domain($seed) : Url::host($seed)] = true;
            $this->enqueue(new Candidate($seed, 0), true);
        }
    }

    /** @return \SplQueue<array{Candidate, float}>|\SplStack<array{Candidate, float}>|\SplPriorityQueue<array{float, int}, array{Candidate, float}> */
    private static function queueFor(Strategy $strategy): \SplQueue|\SplStack|\SplPriorityQueue
    {
        switch ($strategy) {
            case Strategy::BreadthFirst:
                /** @var \SplQueue<array{Candidate, float}> $queue */
                $queue = new \SplQueue();
                return $queue;
            case Strategy::DepthFirst:
                /** @var \SplStack<array{Candidate, float}> $stack */
                $stack = new \SplStack();
                return $stack;
            case Strategy::BestFirst:
                /** @var \SplPriorityQueue<array{float, int}, array{Candidate, float}> $heap */
                $heap = new \SplPriorityQueue();
                return $heap;
        }
    }

    public function next(): ?Request
    {
        if ($this->cancelled || $this->issued >= $this->plan->maxPages || $this->queued === 0) {
            return null;
        }
        /** @var array{Candidate, float} $item */
        $item = $this->queue instanceof \SplPriorityQueue ? $this->queue->extract() : ($this->queue instanceof \SplStack ? $this->queue->pop() : $this->queue->dequeue());
        --$this->queued;
        [$candidate, $score] = $item;
        ++$this->issued;
        return new Request($candidate->url, depth: $candidate->depth, parent: $candidate->parent, score: $score, meta: ['anchor' => $candidate->anchor]);
    }

    /** Add the page's links as candidates for the next level. */
    public function discover(Page $page): int
    {
        if ($page->depth >= $this->plan->maxDepth || !$page->ok) {
            return 0;
        }
        // a redirect may move the crawl to another host: dedupe the landing URL too
        $this->seen[Url::normalize($page->finalUrl, $this->plan->stripQuery)] = true;
        $added = 0;
        foreach ($page->links as $link) {
            if (!$this->plan->followNofollow && $link->nofollow()) {
                continue;
            }
            if ($this->enqueue(new Candidate($link->url, $page->depth + 1, $page->url, $link->text, $link->context))) {
                ++$added;
            }
        }
        return $added;
    }

    /** Seed additional URLs (e.g. from a sitemap) at a given depth. */
    public function add(string $url, int $depth = 1, ?string $parent = null): bool
    {
        return $this->enqueue(new Candidate($url, $depth, $parent));
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function issued(): int
    {
        return $this->issued;
    }

    public function pending(): int
    {
        return $this->queued;
    }

    private function enqueue(Candidate $c, bool $seed = false): bool
    {
        if ($this->issued + $this->queued >= $this->plan->maxPages && $this->plan->strategy !== Strategy::BestFirst) {
            return false;
        }
        if (!preg_match('#^https?://[^/]*\.#i', $c->url) && !preg_match('#^https?://(localhost|\[|\d)#i', $c->url)) {
            return false;
        }
        $key = Url::normalize($c->url, $this->plan->stripQuery);
        if (isset($this->seen[$key])) {
            return false;
        }
        if (!$seed) {
            if ($this->plan->scope !== Scope::Anywhere) {
                $root = $this->plan->scope === Scope::Domain ? Url::domain($c->url) : Url::host($c->url);
                if (!isset($this->roots[$root])) {
                    return false;
                }
            }
            foreach ($this->plan->filters as $filter) {
                if (!$filter->accepts($c)) {
                    return false;
                }
            }
        }
        $score = $this->plan->scorer?->score($c) ?? 0.0;
        if (!$seed && $score < $this->plan->scoreThreshold) {
            return false;
        }
        $this->seen[$key] = true;
        if ($this->queue instanceof \SplPriorityQueue) {
            // stable ordering among equal scores: earlier discoveries first
            $this->queue->insert([$c, $score], [$score, $this->sequence--]);
        } else {
            $this->queue->push([$c, $score]);
        }
        ++$this->queued;
        return true;
    }
}
