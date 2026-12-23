<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Observability;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\Agent;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\LoggingObserver;
use MacroLLM\Observability\NullObserver;
use MacroLLM\Observability\ObservationType;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

final class ObservabilityTest extends TestCase
{
    private function openAiReply(string $content = 'hi there'): string
    {
        return json_encode([
            'id' => 'chatcmpl-1',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 5, 'total_tokens' => 8],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param list<Response> $queue */
    private function makeLLM(array $queue, ?\MacroLLM\Observability\ObserverInterface $observer = null, array $fallback = []): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider(new ProviderConfig(
            apiKey: 'test-key',
            defaultModel: 'gpt-4o',
            baseUrl: 'http://fake-openai.test',
            fallback: $fallback,
        )));
        $providers->register(new AnthropicProvider(new ProviderConfig(
            apiKey: 'test-key',
            defaultModel: 'claude-3-5-sonnet-latest',
            baseUrl: 'http://fake-anthropic.test',
        )));

        $tools = new ToolRegistry();

        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => [
                'openai' => [
                    'api_key' => 'test-key',
                    'default_model' => 'gpt-4o',
                    'base_url' => 'http://fake-openai.test',
                    'fallback' => $fallback,
                ],
                'anthropic' => [
                    'api_key' => 'test-key',
                    'default_model' => 'claude-3-5-sonnet-latest',
                    'base_url' => 'http://fake-anthropic.test',
                ],
            ],
        ]);

        return new MacroLLM(
            $config,
            $providers,
            $tools,
            new SkillRegistry($tools),
            httpHandlerFactory: fn () => $stack,
            observer: $observer,
        );
    }

    public function test_chat_success_emits_request_then_response_with_same_request_id(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply())], $observer);

        $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $types = array_map(fn ($o) => $o->type, $observer->observations);
        $this->assertSame([ObservationType::Request, ObservationType::Response], $types);

        [$request, $response] = $observer->observations;
        $this->assertSame($request->requestId, $response->requestId);
        $this->assertSame('openai', $request->provider);
        $this->assertSame('gpt-4o', $request->model);
        $this->assertGreaterThanOrEqual(0, $response->durationMs);
        $this->assertSame(3, $response->usage->promptTokens);
        $this->assertSame(5, $response->usage->completionTokens);
        $this->assertSame('stop', $response->finishReason);
    }

    public function test_chat_error_emits_request_then_error(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([new Response(400, [], '{"error":{"message":"bad"}}')], $observer);

        try {
            $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));
            $this->fail('expected exception');
        } catch (\Throwable) {
        }

        $types = array_map(fn ($o) => $o->type, $observer->observations);
        $this->assertSame([ObservationType::Request, ObservationType::Error], $types);
        $this->assertNotNull($observer->observations[1]->error);
        $this->assertSame($observer->observations[0]->requestId, $observer->observations[1]->requestId);
    }

    public function test_retry_then_success_emits_retry_before_response(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([
            new Response(503, [], '{"error":{"message":"unavailable"}}'),
            new Response(200, [], $this->openAiReply()),
        ], $observer);

        // retries=1 so the second attempt (same provider) is used, not failover.
        $config = Config::fromArray([
            'default_provider' => 'openai',
            'retries' => 1,
            'retry_delay_ms' => 0,
            'providers' => [
                'openai' => [
                    'api_key' => 'test-key',
                    'default_model' => 'gpt-4o',
                    'base_url' => 'http://fake-openai.test',
                ],
            ],
        ]);

        $tools = new ToolRegistry();
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));
        $stack = HandlerStack::create(new MockHandler([
            new Response(503, [], '{"error":{"message":"unavailable"}}'),
            new Response(200, [], $this->openAiReply()),
        ]));

        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack, observer: $observer);

        $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $types = array_map(fn ($o) => $o->type, $observer->observations);
        $this->assertSame([ObservationType::Request, ObservationType::Retry, ObservationType::Response], $types);
        $this->assertSame(1, $observer->observations[1]->attempt);
        $this->assertSame('503', $observer->observations[1]->reason);
    }

    public function test_failover_emits_failover_then_response_from_secondary(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([
            new Response(503, [], '{"error":{"message":"unavailable"}}'),
            new Response(200, [], json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'text', 'text' => 'from secondary']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 1, 'output_tokens' => 2],
            ], JSON_THROW_ON_ERROR)),
        ], $observer, fallback: ['anthropic']);

        $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $types = array_map(fn ($o) => $o->type, $observer->observations);
        $this->assertContains(ObservationType::Failover, $types);

        $failover = array_values(array_filter($observer->observations, fn ($o) => $o->type === ObservationType::Failover))[0];
        $this->assertSame('openai', $failover->fromProvider);
        $this->assertSame('anthropic', $failover->toProvider);

        $response = end($observer->observations);
        $this->assertSame(ObservationType::Response, $response->type);
        $this->assertSame('anthropic', $response->provider);
    }

    public function test_stream_emits_request_then_response_with_finish_reason(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([
            new Response(200, [], "data: {\"choices\":[{\"delta\":{\"content\":\"hi\"},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n"),
        ], $observer);

        iterator_to_array($llm->stream(new InternalRequest(messages: [InternalMessage::user('hi')])));

        $types = array_map(fn ($o) => $o->type, $observer->observations);
        $this->assertSame([ObservationType::Request, ObservationType::Response], $types);
        $this->assertSame('stop', $observer->observations[1]->finishReason);
    }

    public function test_agent_tool_call_emits_tool_call_observation_with_ok_outcome(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([
            new Response(200, [], json_encode([
                'id' => 'c1', 'model' => 'gpt-4o',
                'choices' => [[
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant', 'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1', 'type' => 'function',
                            'function' => ['name' => 'echo', 'arguments' => '{}'],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], $this->openAiReply('done')),
        ], $observer);

        $tool = new ToolDefinition(
            name: 'echo',
            description: 'echo',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $args) => 'ok',
        );

        $agent = $llm->agent(new AgentConfig(provider: 'openai', tools: [$tool]));
        $agent->run('hi');

        $toolCalls = array_values(array_filter($observer->observations, fn ($o) => $o->type === ObservationType::ToolCall));
        $this->assertCount(1, $toolCalls);
        $this->assertSame('echo', $toolCalls[0]->toolName);
        $this->assertSame('ok', $toolCalls[0]->outcome);
    }

    public function test_agent_denied_tool_call_emits_denied_outcome(): void
    {
        $observer = new RecordingObserver();
        $llm = $this->makeLLM([
            new Response(200, [], json_encode([
                'id' => 'c1', 'model' => 'gpt-4o',
                'choices' => [[
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant', 'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1', 'type' => 'function',
                            'function' => ['name' => 'danger', 'arguments' => '{}'],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], $this->openAiReply('done')),
        ], $observer);

        $tool = new ToolDefinition(
            name: 'danger',
            description: 'danger',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $args) => 'should not run',
            requiresApproval: true,
        );

        $agent = $llm->agent(new AgentConfig(
            provider: 'openai',
            tools: [$tool],
            approveToolCalls: fn ($pending) => \MacroLLM\Approval\Decision::Reject,
        ));
        $agent->run('hi');

        $toolCalls = array_values(array_filter($observer->observations, fn ($o) => $o->type === ObservationType::ToolCall));
        $this->assertCount(1, $toolCalls);
        $this->assertSame('denied', $toolCalls[0]->outcome);
    }

    public function test_observer_that_throws_does_not_break_chat(): void
    {
        $observer = new CallbackObserver(function () {
            throw new \RuntimeException('boom');
        });
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply())], $observer);

        $response = $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $this->assertSame('hi there', $response->content);
    }

    public function test_logging_observer_writes_expected_levels(): void
    {
        $logger = new InMemoryLogger();
        $observer = new LoggingObserver($logger);
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply())], $observer);

        $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $this->assertCount(2, $logger->records);
        $this->assertSame('info', $logger->records[0]['level']);
        $this->assertSame('info', $logger->records[1]['level']);
        $this->assertStringContainsString('request to openai', $logger->records[0]['message']);
        $this->assertStringContainsString('response from openai', $logger->records[1]['message']);
    }

    public function test_logging_observer_writes_error_level(): void
    {
        $logger = new InMemoryLogger();
        $observer = new LoggingObserver($logger);
        $llm = $this->makeLLM([new Response(400, [], '{"error":{"message":"bad"}}')], $observer);

        try {
            $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));
        } catch (\Throwable) {
        }

        $this->assertSame('error', $logger->records[1]['level']);
    }

    public function test_null_observer_default_changes_nothing(): void
    {
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply())]);

        $response = $llm->chat(new InternalRequest(messages: [InternalMessage::user('hi')]));

        $this->assertSame('hi there', $response->content);
    }
}
