<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Llm\HttpRequest;
use Pam\Crawl\Llm\HttpResponse;
use Pam\Crawl\Llm\Transport;
use Pam\Crawl\Page;

/** Offline transport: replies from a queue (or a closure) and records every request. */
final class Fake implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];
    public int $maxConcurrency = 0;

    /** @param list<HttpResponse|string>|\Closure(HttpRequest): (HttpResponse|string) $replies */
    public function __construct(private array|\Closure $replies)
    {
    }

    public function send(array $requests, int $concurrency = 4): array
    {
        $this->maxConcurrency = max($this->maxConcurrency, $concurrency);
        $out = [];
        foreach ($requests as $request) {
            $this->requests[] = $request;
            $reply = $this->replies instanceof \Closure ? ($this->replies)($request) : array_shift($this->replies);
            $out[] = $reply instanceof HttpResponse ? $reply : new HttpResponse(200, (string) $reply);
        }
        return $out;
    }

    /** OpenAI chat/completions body with the given assistant text. */
    public static function openai(string $text, int $prompt = 10, int $completion = 5): string
    {
        return (string) json_encode([
            'model' => 'gpt-4o-mini',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion],
        ]);
    }

    public static function page(string $html, string $url = 'https://shop.example.com/list'): Page
    {
        return new Page(new Response(new Request($url), $url, 200, ['content-type' => ['text/html; charset=utf-8']], $html, 0.0));
    }

    public const string PRODUCTS = <<<'HTML'
<!doctype html><html><head><title>Shop</title></head><body>
<header><nav><a href="/">Home</a></nav></header>
<main>
  <div class="grid">
    <div class="card" data-id="1">
      <h2 class="title">Blue Mug</h2>
      <span class="price">$12.50</span>
      <a class="link" href="/p/blue-mug">View</a>
      <ul class="tags"><li>kitchen</li><li>ceramic</li></ul>
      <div class="seller"><span class="name">ACME</span><span class="rating">4.5</span></div>
    </div>
    <div class="card" data-id="2">
      <h2 class="title">Red Pot</h2>
      <span class="price">$30.00</span>
      <a class="link" href="/p/red-pot">View</a>
      <ul class="tags"><li>kitchen</li></ul>
      <div class="seller"><span class="name">PotCo</span></div>
    </div>
    <div class="card" data-id="3"></div>
  </div>
</main></body></html>
HTML;
}
