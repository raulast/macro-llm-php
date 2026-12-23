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
use MacroLLM\MacroLLM;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/**
 * T7b end to end: an Agent tool round against Anthropic fixtures, where turn 1's response carries
 * thinking + redacted_thinking blocks, asserts turn 2's request body resends them whole, unmodified,
 * in original order, before the tool_use block — per the rule quoted at L20.
 */
final class AgentReasoningStateTest extends TestCase
{
    private function anthropicTurn1ResponseJson(): string
    {
        return json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'content' => [
                ['type' => 'thinking', 'thinking' => 'let me check the weather tool', 'signature' => 'sig-abc'],
                ['type' => 'redacted_thinking', 'data' => 'enc-xyz'],
                ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
            ],
            'model' => 'claude-sonnet-4-5',
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 20, 'output_tokens' => 15],
        ]);
    }

    private function anthropicTurn2ResponseJson(): string
    {
        return json_encode([
            'id' => 'msg_2',
            'type' => 'message',
            'role' => 'assistant',
            'content' => [['type' => 'text', 'text' => 'It is sunny in Rosario.']],
            'model' => 'claude-sonnet-4-5',
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 30, 'output_tokens' => 8],
        ]);
    }

    /** @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history, ?\MacroLLM\Contract\ConversationMemoryInterface $memory = null): MacroLLM
    {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = new Config(defaultProvider: 'anthropic');
        $providerConfig = new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-4-5');
        $providers = new ProviderRegistry();
        $providers->register(new AnthropicProvider($providerConfig));

        return new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack);
    }

    private function weatherTool(): ToolDefinition
    {
        return new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            callable: fn (array $args) => 'sunny',
        );
    }

    public function test_run_resends_anthropic_thinking_and_redacted_thinking_blocks_on_the_tool_turn(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->anthropicTurn1ResponseJson()),
            new Response(200, [], $this->anthropicTurn2ResponseJson()),
        ], $history);

        $response = $llm->agent(new AgentConfig(provider: 'anthropic', tools: [$this->weatherTool()]))
            ->run('What is the weather in Rosario?');

        $this->assertSame('It is sunny in Rosario.', $response->content);
        $this->assertCount(2, $history);

        $turn2Body = json_decode((string) $history[1]['request']->getBody(), true);

        // Find the assistant message (it sits between the user message and the tool_result message).
        $assistantMessage = null;
        foreach ($turn2Body['messages'] as $m) {
            if (($m['role'] ?? null) === 'assistant') {
                $assistantMessage = $m;
            }
        }

        $this->assertNotNull($assistantMessage, 'turn 2 must resend the assistant message with its tool call');
        $this->assertEquals([
            ['type' => 'thinking', 'thinking' => 'let me check the weather tool', 'signature' => 'sig-abc'],
            ['type' => 'redacted_thinking', 'data' => 'enc-xyz'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
        ], $assistantMessage['content']);
    }

    public function test_stream_resends_anthropic_thinking_and_redacted_thinking_blocks_on_the_tool_turn(): void
    {
        $turn1Sse = implode("\n\n", [
            'data: ' . json_encode(['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 20]]]),
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]),
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'let me check the weather tool']]),
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig-abc']]),
            'data: ' . json_encode(['type' => 'content_block_stop', 'index' => 0]),
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'redacted_thinking', 'data' => 'enc-xyz']]),
            'data: ' . json_encode(['type' => 'content_block_stop', 'index' => 1]),
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather']]),
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":"Rosario"}']]),
            'data: ' . json_encode(['type' => 'content_block_stop', 'index' => 2]),
            'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 15]]),
            'event: message_stop',
            'data: [DONE]',
        ]) . "\n\n";

        $turn2Sse = implode("\n\n", [
            'data: ' . json_encode(['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 30]]]),
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]),
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'It is sunny in Rosario.']]),
            'data: ' . json_encode(['type' => 'content_block_stop', 'index' => 0]),
            'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 8]]),
            'event: message_stop',
            'data: [DONE]',
        ]) . "\n\n";

        $history = [];
        $llm = $this->makeLLM([
            new Response(200, ['Content-Type' => 'text/event-stream'], $turn1Sse),
            new Response(200, ['Content-Type' => 'text/event-stream'], $turn2Sse),
        ], $history);

        $agent = $llm->agent(new AgentConfig(provider: 'anthropic', tools: [$this->weatherTool()]));

        $final = null;
        foreach ($agent->stream('What is the weather in Rosario?') as $chunk) {
            if ($chunk->finished) {
                $final = $chunk->response;
            }
        }

        $this->assertNotNull($final);
        $this->assertSame('It is sunny in Rosario.', $final->content);
        $this->assertCount(2, $history);

        $turn2Body = json_decode((string) $history[1]['request']->getBody(), true);
        $assistantMessage = null;
        foreach ($turn2Body['messages'] as $m) {
            if (($m['role'] ?? null) === 'assistant') {
                $assistantMessage = $m;
            }
        }

        $this->assertNotNull($assistantMessage);
        $this->assertEquals([
            ['type' => 'thinking', 'thinking' => 'let me check the weather tool', 'signature' => 'sig-abc'],
            ['type' => 'redacted_thinking', 'data' => 'enc-xyz'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
        ], $assistantMessage['content']);
    }

    public function test_memory_retains_provider_state_across_the_tool_turn(): void
    {
        $history = [];
        $memory = new InMemoryMemory();
        $llm = $this->makeLLM([
            new Response(200, [], $this->anthropicTurn1ResponseJson()),
            new Response(200, [], $this->anthropicTurn2ResponseJson()),
        ], $history);

        $llm->agent(new AgentConfig(provider: 'anthropic', tools: [$this->weatherTool()], memory: $memory))
            ->run('What is the weather in Rosario?');

        $assistantMessages = array_values(array_filter(
            $memory->getHistory(),
            fn ($m) => $m->role === \MacroLLM\Message\Role::Assistant,
        ));

        // One assistant message per turn: the first carries the thinking/redacted_thinking blocks (the tool-use
        // turn); the second is the final plain-text turn and carries no reasoning state.
        $this->assertCount(2, $assistantMessages);
        $this->assertSame([
            'anthropic' => [
                ['type' => 'thinking', 'thinking' => 'let me check the weather tool', 'signature' => 'sig-abc'],
                ['type' => 'redacted_thinking', 'data' => 'enc-xyz'],
            ],
        ], $assistantMessages[0]->providerState);
        $this->assertNull($assistantMessages[1]->providerState);
    }
}
