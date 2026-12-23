<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Agent;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\MacroLLM;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

final class AgentCostTest extends TestCase
{
    private function turnJson(?array $toolCalls, int $promptTokens, int $completionTokens): string
    {
        $message = ['role' => 'assistant', 'content' => $toolCalls === null ? 'done' : null];
        $finishReason = 'stop';

        if ($toolCalls !== null) {
            $message['tool_calls'] = $toolCalls;
            $finishReason = 'tool_calls';
        }

        return json_encode([
            'id' => 'chatcmpl-test', 'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finishReason]],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $promptTokens + $completionTokens],
        ], JSON_THROW_ON_ERROR);
    }

    private function toolCall(): array
    {
        return [[
            'id' => 'tc_1', 'type' => 'function',
            'function' => ['name' => 'noop', 'arguments' => '{}'],
        ]];
    }

    private function makeLLM(array $queue): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => ['openai' => [
                'api_key' => 'test-key', 'default_model' => 'gpt-4o', 'base_url' => 'http://fake-openai.test',
            ]],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));

        return new MacroLLM($config, $providers, new ToolRegistry(), new SkillRegistry(new ToolRegistry()),
            httpHandlerFactory: fn () => $stack);
    }

    public function test_run_total_sums_cost_across_two_turns(): void
    {
        $llm = $this->makeLLM([
            new Response(200, [], $this->turnJson($this->toolCall(), 1000, 500)),
            new Response(200, [], $this->turnJson(null, 2000, 1000)),
        ]);

        $agent = $llm->agent(new AgentConfig(
            provider: 'openai',
            tools: [new ToolDefinition('noop', 'no-op', ['type' => 'object', 'properties' => []], fn () => 'ok')],
        ));

        $agent->run('go');

        // turn 1: 1000*2.5/1e6=0.0025, 500*10/1e6=0.005 -> 0.0075
        // turn 2: 2000*2.5/1e6=0.005, 1000*10/1e6=0.01 -> 0.015
        // total: 0.0225
        $this->assertNotNull($agent->lastRunCost());
        $this->assertSame(0.0225, $agent->lastRunCost()->total);
    }

    /**
     * A turn with zero usage on both sides is treated as "no usage reported" (L13), which makes that turn's cost
     * null — and a partial sum would mislead, so the whole run total is null too (documented in Agent::run()).
     */
    public function test_run_total_is_null_when_one_turn_cost_is_unknown(): void
    {
        $llm = $this->makeLLM([
            new Response(200, [], $this->turnJson($this->toolCall(), 0, 0)),
            new Response(200, [], $this->turnJson(null, 2000, 1000)),
        ]);

        $agent = $llm->agent(new AgentConfig(
            provider: 'openai',
            tools: [new ToolDefinition('noop', 'no-op', ['type' => 'object', 'properties' => []], fn () => 'ok')],
        ));

        $agent->run('go');

        $this->assertNull($agent->lastRunCost());
    }
}
