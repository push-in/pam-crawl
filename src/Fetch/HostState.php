<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/** Per-host politeness: concurrent slots, minimum spacing and adaptive back-off. */
final class HostState
{
    /** @var \SplQueue<Request> */
    public \SplQueue $queue;
    public bool $robotsChecked = false;
    public bool $robotsInFlight = false;
    private int $inFlight = 0;
    private float $lastStart = 0.0;
    private float $pausedUntil = 0.0;

    public function __construct(public int $slots, public float $delay, private readonly float $jitter = 0.0)
    {
        $this->queue = new \SplQueue();
    }

    public function ready(float $now): bool
    {
        return !$this->queue->isEmpty() && $this->inFlight < $this->slots && $now >= $this->readyAt();
    }

    public function readyAt(): float
    {
        return max($this->pausedUntil, $this->lastStart + $this->delay);
    }

    public function begin(float $now): void
    {
        ++$this->inFlight;
        $this->lastStart = $this->jitter > 0 ? $now + mt_rand(0, (int) ($this->jitter * 1000)) / 1000 : $now;
    }

    public function end(): void
    {
        $this->inFlight = max(0, $this->inFlight - 1);
    }

    /** The server pushed back (429/503): serialize and space out this host. */
    public function throttle(float $seconds): void
    {
        $this->slots = 1;
        $this->delay = max($this->delay * 2, 1.0, min($seconds, 10.0));
        $this->pausedUntil = microtime(true) + $seconds;
    }

    public function idle(): bool
    {
        return $this->queue->isEmpty() && $this->inFlight === 0 && !$this->robotsInFlight;
    }
}
