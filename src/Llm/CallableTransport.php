<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** Transport backed by a closure (tests, mocks, custom HTTP stacks). */
final readonly class CallableTransport implements Transport
{
    /** @param \Closure(HttpRequest): HttpResponse $handler */
    public function __construct(private \Closure $handler)
    {
    }

    public function send(array $requests, int $concurrency = 4): array
    {
        return array_map(fn (HttpRequest $r) => ($this->handler)($r), $requests);
    }
}
