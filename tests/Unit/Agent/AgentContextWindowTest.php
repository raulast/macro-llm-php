<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Agent;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Agent\Memory\InMemoryMemory;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Context\ContextWindow;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

final class AgentContextWindowTest extends TestCase
{
    private function openAIResponseJson(?string $content, ?array $toolCalls = null): string
    {
        $message = ['role' => 'assistant', 'content' => $content];
        $finishReason = 'stop';
        if ($toolCalls !== null) {
            $message['tool_calls'] = $toolCalls;
            $finishReason = 'tool_calls';
        }

        return json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => $message,
                'finish_reason' => $finishReason,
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

    private function sentMessageCount(array $historyEntry): int
    {
        $body = json_decode((string) $historyEntry['request']->getBody(), true);

        return count($body['messages']);
    }

    public function test_today_an_agent_with_long_memory_and_no_context_window_sends_everything(): void
    {
        $memory = new InMemoryMemory();
        for ($i = 0; $i < 20; $i++) {
            $memory->append(InternalMessage::user(str_repeat('x', 100)));
        }

        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->openAIResponseJson('ok')),
        ], $history);

        $llm->agent(new AgentConfig(provider: 'openai', memory: $memory))->run('one more question');

        // No ContextWindow configured -> every memory message plus the new one is sent, unmodified.
        $this->assertSame(21, $this->sentMessageCount($history[0]));
    }

    public function test_context_window_trims_what_is_sent_on_turn_one_while_memory_keeps_everything(): void
    {
        $memory = new InMemoryMemory();
        for ($i = 0; $i < 20; $i++) {
            $memory->append(InternalMessage::user(str_repeat('x', 100)));
        }

        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->openAIResponseJson('ok')),
        ], $history);

        $llm->agent(new AgentConfig(
            provider: 'openai',
            memory: $memory,
            contextWindow: new ContextWindow(maxTokens: 50),
        ))->run('one more question');

        $this->assertLessThan(21, $this->sentMessageCount($history[0]));
        // Memory itself was never touched by fitting.
        $this->assertCount(21, $memory->getHistory());
    }

    public function test_context_window_trims_on_turn_two_as_well(): void
    {
        $memory = new InMemoryMemory();
        for ($i = 0; $i < 20; $i++) {
            $memory->append(InternalMessage::user(str_repeat('x', 100)));
        }

        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->openAIResponseJson(null, [[
                'id' => 'tc_1',
                'type' => 'function',
                'function' => ['name' => 'noop', 'arguments' => '{}'],
            ]])),
            new Response(200, [], $this->openAIResponseJson('final')),
        ], $history);

        $tool = new \MacroLLM\Tool\ToolDefinition(
            name: 'noop',
            description: 'does nothing',
            parameters: ['type' => 'object'],
            callable: fn (array $args) => 'done',
        );

        $llm->agent(new AgentConfig(
            provider: 'openai',
            memory: $memory,
            tools: [$tool],
            contextWindow: new ContextWindow(maxTokens: 50),
        ))->run('one more question');

        $this->assertCount(2, $history);
        $this->assertLessThan(21, $this->sentMessageCount($history[0]));
        $this->assertLessThan(23, $this->sentMessageCount($history[1]));
    }
}
