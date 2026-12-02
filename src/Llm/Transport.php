<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** Sends LLM HTTP requests; swap in a fake for offline tests. */
interface Transport
{
    /**
     * @param list<HttpRequest> $requests
     * @return list<HttpResponse> one response per request, same order
     */
    public function send(array $requests, int $concurrency = 4): array;
}
