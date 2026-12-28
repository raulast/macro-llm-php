<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Agent;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\MacroLLM;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\WebSearch;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/**
 * T4/S4: server tool blocks (web search) never reach tool execution, and travel unchanged across turns
 * (encrypted_content must be resent byte-for-byte or Anthropic 400s).
 */
final class AgentWebSearchTest extends TestCase
{
    private const SERVER_BLOCKS = [
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'weather Rosario']],
        [
            'type' => 'web_search_tool_result',
            'tool_use_id' => 'srvtoolu_1',
            'content' => [['type' => 'web_search_result', 'url' => 'https://example.com', 'title' => 'Weather', 'encrypted_content' => 'enc-abc']],
        ],
    ];

    private function turn1ResponseJson(): string
    {
        return json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'content' => [
                ...self::SERVER_BLOCKS,
                ['type' => 'text', 'text' => 'It is sunny.', 'citations' => [[
                    'type' => 'web_search_result_location', 'url' => 'https://example.com', 'title' => 'Weather', 'encrypted_index' => 'idx', 'cited_text' => 'sunny',
                ]]],
                ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
            ],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 20, 'output_tokens' => 15, 'server_tool_use' => ['web_search_requests' => 1]],
        ]);
    }

    private function turn2ResponseJson(): string
    {
        return json_encode([
            'id' => 'msg_2',
            'type' => 'message',
            'role' => 'assistant',
            'content' => [['type' => 'text', 'text' => 'Done.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 30, 'output_tokens' => 8],
        ]);
    }

    /** @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history): MacroLLM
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

    public function test_agent_does_not_execute_server_tool_use_as_a_tool_call(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->turn1ResponseJson()),
            new Response(200, [], $this->turn2ResponseJson()),
        ], $history);

        $executed = [];
        $agent = $llm->agent(new AgentConfig(
            provider: 'anthropic',
            tools: [$this->weatherTool()],
            options: new GenerationOptions(webSearch: new WebSearch()),
            onStep: function ($step) use (&$executed) {
                if ($step->type === \MacroLLM\Agent\AgentStepType::ToolCall) {
                    $executed[] = $step->toolCall->name;
                }
            },
        ));

        $agent->run('What is the weather in Rosario?');

        // Only the real client tool ran; web_search was never offered to the executor.
        $this->assertSame(['get_weather'], $executed);
    }

    public function test_turn2_request_resends_server_blocks_unchanged_before_tool_use(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            new Response(200, [], $this->turn1ResponseJson()),
            new Response(200, [], $this->turn2ResponseJson()),
        ], $history);

        $llm->agent(new AgentConfig(
            provider: 'anthropic',
            tools: [$this->weatherTool()],
            options: new GenerationOptions(webSearch: new WebSearch()),
        ))->run('What is the weather in Rosario?');

        $this->assertCount(2, $history);

        $turn2Body = json_decode((string) $history[1]['request']->getBody(), true);
        $assistantMessage = null;
        foreach ($turn2Body['messages'] as $m) {
            if (($m['role'] ?? null) === 'assistant') {
                $assistantMessage = $m;
            }
        }

        $this->assertNotNull($assistantMessage);
        $this->assertSame([
            ...self::SERVER_BLOCKS,
            ['type' => 'text', 'text' => 'It is sunny.'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
        ], $assistantMessage['content']);

        // The web_search tool is also re-sent on turn 2.
        $names = array_column($turn2Body['tools'], 'name');
        $this->assertContains('web_search', $names);
    }
}
