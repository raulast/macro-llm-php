<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Context;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Context\EstimatingTokenCounter;
use MacroLLM\Context\SummarizeOldestStrategy;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

final class SummarizeOldestStrategyTest extends TestCase
{
    private function openAIResponseJson(string $content): string
    {
        return json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ]);
    }

    /** @param list<Response> $queue @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history): MacroLLM
    {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = new Config(defaultProvider: 'openai');
        $providerConfig = new ProviderConfig(
            apiKey: 'test-key',
            defaultModel: 'gpt-4o',
            baseUrl: 'http://fake-openai.test',
        );
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));

        return new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack);
    }

    public function test_summarizes_dropped_messages_and_inserts_one_summary_message(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->openAIResponseJson('Summary: discussed topic X and Y.')),
        ], $history);

        $strategy = new SummarizeOldestStrategy($llm, 'openai');
        $counter = new EstimatingTokenCounter();

        $system = InternalMessage::system('sys prompt');
        $old = InternalMessage::user(str_repeat('a', 400));
        $recent = InternalMessage::user('latest question');

        // Without a summary: 12 + 142 + 13 = 167 > 80. With it: sys 12 + summary (66 bytes: 22+8) 30 + recent 13 = 55 <= 80.
        $result = $strategy->fit([$system, $old, $recent], 80, $counter);

        $sentBody = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString(
            str_repeat('a', 400),
            $sentBody,
            'the dropped message must be in the summary call body',
        );

        $this->assertSame($system, $result[0]);
        $this->assertSame(
            'Summary of earlier conversation: Summary: discussed topic X and Y.',
            $result[1]->content,
        );
        $this->assertSame($recent, $result[2]);
    }

    public function test_falls_back_to_truncation_when_the_summary_call_fails(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(500, [], 'boom'),
        ], $history);

        $strategy = new SummarizeOldestStrategy($llm, 'openai');
        $counter = new EstimatingTokenCounter();

        $system = InternalMessage::system('sys prompt');
        $old = InternalMessage::user(str_repeat('a', 400));
        $recent = InternalMessage::user('latest question');

        $result = $strategy->fit([$system, $old, $recent], 40, $counter);

        // No exception: falls back to plain truncation (summary message never inserted).
        $this->assertSame([$system, $recent], $result);
    }

    public function test_falls_back_to_truncation_when_the_summary_is_still_too_long(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->openAIResponseJson(str_repeat('s', 400))),
        ], $history);

        $strategy = new SummarizeOldestStrategy($llm, 'openai');
        $counter = new EstimatingTokenCounter();

        $system = InternalMessage::system('sys prompt');
        $old = InternalMessage::user(str_repeat('a', 400));
        $recent = InternalMessage::user('latest question');

        $result = $strategy->fit([$system, $old, $recent], 40, $counter);

        $this->assertSame([$system, $recent], $result);
    }
}
