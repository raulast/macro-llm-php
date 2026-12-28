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
use MacroLLM\Message\ToolChoice;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/**
 * S1: a forced {@see ToolChoice} must apply only to the first model turn of an agent run, or the loop
 * would be forced to call a tool forever.
 */
final class AgentToolChoiceTest extends TestCase
{
    private function toolCallResponseJson(): string
    {
        return json_encode([
            'id' => 'chatcmpl-1', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'tc_1', 'type' => 'function',
                        'function' => ['name' => 'get_weather', 'arguments' => '{}'],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ]);
    }

    private function finalResponseJson(): string
    {
        return json_encode([
            'id' => 'chatcmpl-2', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => 'done'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ]);
    }

    public function test_tool_choice_applies_to_first_turn_only(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], $this->toolCallResponseJson()),
            new Response(200, [], $this->finalResponseJson()),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = new Config(defaultProvider: 'openai');
        $providerConfig = new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o', baseUrl: 'http://fake.test');
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));
        $llm = new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack);

        $tool = new ToolDefinition(
            name: 'get_weather',
            description: 'd',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $a) => 'sunny',
        );

        $agent = $llm->agent(new AgentConfig(
            provider: 'openai',
            tools: [$tool],
            options: new GenerationOptions(toolChoice: ToolChoice::required()),
        ));

        $response = $agent->run('weather?');

        $this->assertSame('done', $response->content);
        $this->assertCount(2, $history);

        $firstBody = json_decode((string) $history[0]['request']->getBody(), true);
        $secondBody = json_decode((string) $history[1]['request']->getBody(), true);

        $this->assertSame('required', $firstBody['tool_choice']);
        $this->assertArrayNotHasKey('tool_choice', $secondBody);
    }
}
