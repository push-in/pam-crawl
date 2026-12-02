<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\HttpResponse;
use PHPUnit\Framework\TestCase;

final class OllamaNativeTest extends TestCase
{
    public function testOllamaUsesNativeChatWithContextSizedToPrompt(): void
    {
        $client = new Client(new Config('ollama/qwen2.5:7b'));
        $request = $client->request(str_repeat('word ', 20_000), ['json' => true, 'temperature' => 0.1]);
        self::assertSame('http://localhost:11434/api/chat', $request->url);
        $body = json_decode($request->body, true);
        self::assertIsArray($body);
        self::assertFalse($body['stream']);
        self::assertSame('json', $body['format']);
        self::assertGreaterThanOrEqual(32768, $body['options']['num_ctx']);
        self::assertSame(0.1, $body['options']['temperature']);
    }

    public function testParsesNativeResponse(): void
    {
        $client = new Client(new Config('ollama/qwen2.5:7b'));
        $completion = $client->parse(new HttpResponse(200, '{"model":"qwen2.5:7b","message":{"role":"assistant","content":"pong"},"done":true,"done_reason":"stop","prompt_eval_count":12,"eval_count":2}', []));
        self::assertSame('pong', $completion->text);
        self::assertSame(14, $completion->usage->totalTokens);
        self::assertSame('stop', $completion->finishReason);
    }
}
