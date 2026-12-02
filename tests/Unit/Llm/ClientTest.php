<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config;
use Pam\Crawl\Llm\HttpResponse;
use Pam\Crawl\Llm\LlmException;
use Pam\Crawl\Llm\Wire;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    public function testConfigProvidersAndTokens(): void
    {
        $a = new Config('anthropic', 'k');
        $this->assertSame([Wire::Anthropic, 'claude-sonnet-5-5', 'https://api.anthropic.com/v1'], [$a->wire, $a->model, $a->baseUrl]);
        $o = new Config('openrouter/anthropic/claude-3.5-haiku', 'k');
        $this->assertSame(['openrouter', 'anthropic/claude-3.5-haiku', Wire::OpenAi], [$o->vendor, $o->model, $o->wire]);
        $this->assertSame('http://localhost:11434/v1', (new Config('ollama/llama3'))->baseUrl);
        $this->assertSame(Wire::Gemini, (new Config('gemini/gemini-2.5-pro', 'k'))->wire);
        $this->assertSame('https://my.proxy/v1', (new Config('custom/model-x', 'k', 'https://my.proxy/v1/'))->baseUrl);

        putenv('PAM_TEST_LLM_KEY=from-env');
        $this->assertSame('from-env', (new Config('groq/llama', 'env:PAM_TEST_LLM_KEY'))->apiToken());
        putenv('PAM_TEST_LLM_KEY');
        $this->assertStringNotContainsString('secret', print_r(new Config('openai', 'secret'), true), 'token hidden from dumps');

        $this->expectException(\InvalidArgumentException::class);
        new Config('unknownvendor/model');
    }

    public function testOpenAiWire(): void
    {
        $fake = new Fake([Fake::openai('{"ok":true}', 12, 3)]);
        $client = new Client(new Config('openai/gpt-4o-mini', 'sk-test', temperature: 0.1, maxTokens: 50), $fake);
        $res = $client->chat([['role' => 'system', 'content' => 'S'], ['role' => 'user', 'content' => 'U']], ['schema' => ['type' => 'object', 'title' => 'Thing']]);
        $req = $fake->requests[0];
        $this->assertSame('https://api.openai.com/v1/chat/completions', $req->url);
        $this->assertSame('Bearer sk-test', $req->headers['Authorization']);
        $body = $req->json();
        $this->assertSame('gpt-4o-mini', $body['model']);
        $this->assertSame([['role' => 'system', 'content' => 'S'], ['role' => 'user', 'content' => 'U']], $body['messages']);
        $this->assertSame(50, $body['max_completion_tokens']);
        $this->assertSame('json_schema', $body['response_format']['type']);
        $this->assertSame('Thing', $body['response_format']['json_schema']['name']);
        $this->assertSame(['ok' => true], $res->json());
        $this->assertSame([12, 3, 15, 1], [$client->usage->promptTokens, $client->usage->completionTokens, $client->usage->totalTokens, $client->usage->requests]);
        $this->assertStringNotContainsString('sk-test', print_r($req, true));

        // groq: json_object fallback, schema moved into the system prompt, max_tokens
        $fake = new Fake([Fake::openai('{}')]);
        (new Client(new Config('groq/llama', 'g', maxTokens: 9), $fake))->chat('hi', ['schema' => ['type' => 'object']]);
        $body = $fake->requests[0]->json();
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
        $this->assertSame('system', $body['messages'][0]['role']);
        $this->assertStringContainsString('JSON Schema', $body['messages'][0]['content']);
        $this->assertSame(9, $body['max_tokens']);
    }

    public function testAnthropicWire(): void
    {
        $reply = json_encode(['model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'thinking', 'thinking' => '...'], ['type' => 'text', 'text' => 'Hello']],
            'usage' => ['input_tokens' => 20, 'output_tokens' => 4, 'cache_read_input_tokens' => 5]]);
        $fake = new Fake([(string) $reply]);
        $client = new Client(new Config('anthropic', 'ak'), $fake);
        $res = $client->chat([['role' => 'system', 'content' => 'Be brief'], ['role' => 'user', 'content' => 'a'], ['role' => 'user', 'content' => 'b']], ['json' => true]);
        $req = $fake->requests[0];
        $this->assertSame('https://api.anthropic.com/v1/messages', $req->url);
        $this->assertSame('ak', $req->headers['x-api-key']);
        $this->assertSame('2023-06-01', $req->headers['anthropic-version']);
        $body = $req->json();
        $this->assertSame('claude-sonnet-5-5', $body['model']);
        $this->assertSame(8192, $body['max_tokens']);
        $this->assertSame([['role' => 'user', 'content' => "a\n\nb"]], $body['messages'], 'consecutive turns merged');
        $this->assertStringStartsWith('Be brief', $body['system']);
        $this->assertStringContainsString('valid JSON', $body['system']);
        $this->assertSame('Hello', $res->text);
        $this->assertSame('end_turn', $res->finishReason);
        $this->assertSame([25, 4, 29], [$res->usage->promptTokens, $res->usage->completionTokens, $res->usage->totalTokens]);
    }

    public function testGeminiWire(): void
    {
        $reply = json_encode(['candidates' => [['content' => ['parts' => [['text' => 'thinking', 'thought' => true], ['text' => '[1,2]']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 7, 'candidatesTokenCount' => 2, 'thoughtsTokenCount' => 3, 'totalTokenCount' => 12]]);
        $fake = new Fake([(string) $reply]);
        $res = (new Client(new Config('gemini/gemini-2.5-flash', 'gk', temperature: 0.0), $fake))
            ->chat([['role' => 'system', 'content' => 'S'], ['role' => 'user', 'content' => 'U'], ['role' => 'assistant', 'content' => 'A']], ['json' => true]);
        $req = $fake->requests[0];
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', $req->url);
        $this->assertSame('gk', $req->headers['x-goog-api-key']);
        $body = $req->json();
        $this->assertSame([['role' => 'user', 'parts' => [['text' => 'U']]], ['role' => 'model', 'parts' => [['text' => 'A']]]], $body['contents']);
        $this->assertSame('S', $body['systemInstruction']['parts'][0]['text']);
        $this->assertSame(['temperature' => 0.0, 'responseMimeType' => 'application/json'], $body['generationConfig']);
        $this->assertSame([1, 2], $res->json());
        $this->assertSame([7, 5, 12], [$res->usage->promptTokens, $res->usage->completionTokens, $res->usage->totalTokens]);
    }

    public function testRetriesOn429And5xxThenSucceeds(): void
    {
        $fake = new Fake([new HttpResponse(429, '{"error":{"message":"slow down"}}', ['retry-after' => '0']), new HttpResponse(503, 'busy'), Fake::openai('done')]);
        $client = new Client(new Config('openai', 'k', backoffBaseDelay: 0.0), $fake);
        $this->assertSame('done', $client->chat('x')->text);
        $this->assertCount(3, $fake->requests);
    }

    public function testGivesUpAfterMaxAttemptsAndDoesNotRetry4xx(): void
    {
        $fake = new Fake([new HttpResponse(500, ''), new HttpResponse(500, ''), new HttpResponse(500, '{"error":{"message":"boom"}}')]);
        try {
            (new Client(new Config('openai', 'k', backoffBaseDelay: 0.0), $fake))->chat('x');
            $this->fail('expected exception');
        } catch (LlmException $e) {
            $this->assertSame(500, $e->status);
            $this->assertStringContainsString('boom', $e->getMessage());
            $this->assertCount(3, $fake->requests);
        }
        $fake = new Fake([new HttpResponse(401, '{"error":{"message":"bad key"}}')]);
        $this->expectExceptionMessage('LLM HTTP 401: bad key');
        try {
            (new Client(new Config('openai', 'k', backoffBaseDelay: 0.0), $fake))->chat('x');
        } finally {
            $this->assertCount(1, $fake->requests);
        }
    }

    public function testChatManyKeepsOrderAndIsolatesFailures(): void
    {
        $fake = new Fake(static fn ($req) => str_contains($req->body, 'fail')
            ? new HttpResponse(400, '{"error":{"message":"nope"}}')
            : Fake::openai('echo:' . $req->json()['messages'][0]['content']));
        $client = new Client(new Config('openai', 'k'), $fake);
        $out = $client->chatMany(['a', 'fail', 'c'], [], 2);
        $this->assertSame('echo:a', $out[0]->text);
        $this->assertInstanceOf(LlmException::class, $out[1]);
        $this->assertSame('echo:c', $out[2]->text);
        $this->assertSame(2, $fake->maxConcurrency);
    }

    public function testMissingKeyFailsFastWithoutNetwork(): void
    {
        $fake = new Fake([]);
        $saved = getenv('ANTHROPIC_API_KEY');
        putenv('ANTHROPIC_API_KEY');
        try {
            $this->expectException(LlmException::class);
            (new Client(new Config('anthropic'), $fake))->chat('x');
        } finally {
            if ($saved !== false) {
                putenv('ANTHROPIC_API_KEY=' . $saved);
            }
            $this->assertSame([], $fake->requests);
        }
    }
}
