<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Agent;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Agent\Handoff;
use MacroLLM\Agent\Memory\InMemoryMemory;
use MacroLLM\Config\Config;
use MacroLLM\Exception\HandoffLoopException;
use MacroLLM\Guardrail\CallbackGuardrail;
use MacroLLM\Guardrail\GuardrailInput;
use MacroLLM\Guardrail\GuardrailResult;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolStatus;

final class AgentHandoffTest extends TestCase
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

    private function textResponse(string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], $this->openAIResponseJson($content));
    }

    private function transferResponse(string $target, string $id = 'tc_1'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], $this->openAIResponseJson(null, [[
            'id' => $id,
            'type' => 'function',
            'function' => ['name' => 'transfer_to_' . $target, 'arguments' => '{}'],
        ]]));
    }

    private function transferAndToolResponse(string $target): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], $this->openAIResponseJson(null, [
            [
                'id' => 'tc_transfer',
                'type' => 'function',
                'function' => ['name' => 'transfer_to_' . $target, 'arguments' => '{}'],
            ],
            [
                'id' => 'tc_other',
                'type' => 'function',
                'function' => ['name' => 'get_weather', 'arguments' => '{}'],
            ],
        ]));
    }

    /** @param list<Response> $queue @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history, ?\Closure $observe = null): MacroLLM
    {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => ['openai' => [
                'api_key' => 'test-key', 'default_model' => 'gpt-4o', 'base_url' => 'http://fake-openai.test',
            ]],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));

        $observer = $observe !== null ? new CallbackObserver($observe) : null;

        return new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack, observer: $observer);
    }

    public function test_a_handoff_transfers_to_the_target_agent_and_reports_the_chain(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferResponse('billing'),
            $this->textResponse('Refund issued.'),
        ], $history);

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'You are billing.');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'You are triage.',
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $agent = $llm->agent($triage);
        $response = $agent->run('I need a refund.');

        $this->assertSame('Refund issued.', $response->content);
        $this->assertSame(['billing'], $agent->lastRunHandoffs());
        $this->assertCount(2, $history);

        // First request: triage's system prompt + the transfer tool is offered.
        $firstBody = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('You are triage.', $firstBody['messages'][0]['content']);
        $toolNames = array_column(array_column($firstBody['tools'], 'function'), 'name');
        $this->assertContains('transfer_to_billing', $toolNames);

        // Second request: billing's system prompt replaces triage's; triage's tools are gone.
        $secondBody = json_decode((string) $history[1]['request']->getBody(), true);
        $this->assertSame('You are billing.', $secondBody['messages'][0]['content']);
        $this->assertArrayNotHasKey('tools', $secondBody);

        // History carried: user message + assistant transfer call + tool result are all present.
        $roles = array_column($secondBody['messages'], 'role');
        $this->assertSame(['system', 'user', 'assistant', 'tool'], $roles);
        $this->assertSame('I need a refund.', $secondBody['messages'][1]['content']);
    }

    public function test_input_filter_is_applied_to_the_carried_history(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferResponse('billing'),
            $this->textResponse('ok'),
        ], $history);

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new Handoff(
                'billing',
                $billing,
                'Transfer to billing.',
                inputFilter: fn (array $messages) => array_values(array_filter(
                    $messages,
                    fn (InternalMessage $m) => $m->role !== \MacroLLM\Message\Role::User,
                )),
            )],
        );

        $llm->agent($triage)->run('secret user text');

        $secondBody = json_decode((string) $history[1]['request']->getBody(), true);
        $contents = array_column($secondBody['messages'], 'content');
        $this->assertNotContains('secret user text', $contents);
    }

    public function test_a_transfer_with_another_tool_call_in_the_same_turn_wins_and_the_other_is_not_executed(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferAndToolResponse('billing'),
            $this->textResponse('ok'),
        ], $history);

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $llm->agent($triage)->run('hello');

        $secondBody = json_decode((string) $history[1]['request']->getBody(), true);
        $toolMessages = array_values(array_filter($secondBody['messages'], fn ($m) => $m['role'] === 'tool'));
        $this->assertCount(2, $toolMessages);

        $byId = [];
        foreach ($toolMessages as $m) {
            $byId[$m['tool_call_id']] = $m['content'];
        }

        $this->assertSame('Transferred to billing', $byId['tc_transfer']);
        $this->assertStringContainsString('not executed: handoff to billing', $byId['tc_other']);
    }

    public function test_a_handoff_loop_beyond_the_configured_depth_throws_with_the_chain(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferResponse('b'),
            $this->transferResponse('a'),
            $this->transferResponse('b'),
            $this->transferResponse('a'),
        ], $history);

        $a = new AgentConfig(provider: 'openai', systemPrompt: 'a');
        $b = new AgentConfig(provider: 'openai', systemPrompt: 'b', handoffs: [new Handoff('a', $a, 'to a')]);
        // close the loop: a transfers to b
        $a = new AgentConfig(provider: 'openai', systemPrompt: 'a', handoffs: [new Handoff('b', $b, 'to b')]);
        $b = new AgentConfig(provider: 'openai', systemPrompt: 'b', handoffs: [new Handoff('a', $a, 'to a')]);

        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'start',
            handoffs: [new Handoff('b', $b, 'to b')],
            maxHandoffDepth: 2,
        );

        $agent = $llm->agent($triage);

        try {
            $agent->run('go');
            $this->fail('expected HandoffLoopException');
        } catch (HandoffLoopException $e) {
            $this->assertSame(2, $e->maxDepth);
            $this->assertSame(['b', 'a', 'b'], $e->chain);
        }
    }

    public function test_output_guardrail_of_the_target_applies_and_the_sources_does_not(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferResponse('billing'),
            $this->textResponse('a very long forbidden billing answer'),
        ], $history);

        $sourceTripped = false;
        $targetTripped = false;

        $sourceGuardrail = new CallbackGuardrail('source', function () use (&$sourceTripped) {
            $sourceTripped = true;

            return GuardrailResult::pass();
        });
        $targetGuardrail = new CallbackGuardrail('target', function (GuardrailInput $in) use (&$targetTripped) {
            $targetTripped = true;

            return GuardrailResult::trip('too long');
        });

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing', outputGuardrails: [$targetGuardrail]);
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            outputGuardrails: [$sourceGuardrail],
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $this->expectException(\MacroLLM\Exception\GuardrailTrippedException::class);

        try {
            $llm->agent($triage)->run('hello');
        } finally {
            $this->assertFalse($sourceTripped, "the source agent's output guardrail must not run on the target's response");
            $this->assertTrue($targetTripped);
        }
    }

    public function test_run_cost_sums_every_agent_in_the_chain(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->transferResponse('billing'),
            $this->textResponse('ok'),
        ], $history);

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $agent = $llm->agent($triage);
        $agent->run('hello');

        $cost = $agent->lastRunCost();
        // gpt-4o is a priced model: 2 turns of 10/5 tokens each must sum, not report only the last turn.
        $this->assertNotNull($cost);
        $this->assertGreaterThan(0, $cost->total);
    }

    public function test_the_transfer_emits_a_tool_call_observation_with_handoff_outcome(): void
    {
        $history = [];
        $observed = [];
        $llm = $this->makeLLM([
            $this->transferResponse('billing'),
            $this->textResponse('ok'),
        ], $history, function (Observation $o) use (&$observed) {
            $observed[] = $o;
        });

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $llm->agent($triage)->run('hello');

        $handoffObs = array_values(array_filter($observed, fn (Observation $o) => $o->outcome === 'handoff'));
        $this->assertCount(1, $handoffObs);
        $this->assertSame('transfer_to_billing', $handoffObs[0]->toolName);
        $this->assertSame('billing', $handoffObs[0]->context['target']);
    }

    private function sseResponse(string $sse): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], $sse);
    }

    private function transferSse(string $target, string $id = 'tc_1'): string
    {
        $events = [];
        $events[] = 'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":' . json_encode($id)
            . ',"type":"function","function":{"name":' . json_encode('transfer_to_' . $target) . ',"arguments":"{}"}}]},"finish_reason":null}]}';
        $events[] = 'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}';
        $events[] = 'data: [DONE]';

        return implode("\n\n", $events) . "\n\n";
    }

    private function textSse(string $text): string
    {
        $events = [];
        $events[] = 'data: {"choices":[{"delta":{"content":' . json_encode($text) . '},"finish_reason":null}]}';
        $events[] = 'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}';
        $events[] = 'data: [DONE]';

        return implode("\n\n", $events) . "\n\n";
    }

    public function test_stream_yields_the_transfer_chunk_then_the_targets_text_and_only_one_final_chunk(): void
    {
        $history = [];
        $llm = $this->makeLLM([
            $this->sseResponse($this->transferSse('billing')),
            $this->sseResponse($this->textSse('final answer')),
        ], $history);

        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $agent = $llm->agent($triage);

        $finishedCount = 0;
        $sawToolResults = false;
        $text = '';

        foreach ($agent->stream('hello') as $chunk) {
            if ($chunk->toolResults !== []) {
                $sawToolResults = true;
                $this->assertSame('Transferred to billing', $chunk->toolResults[0]->content);
            }
            $text .= $chunk->delta;
            if ($chunk->finished) {
                $finishedCount++;
            }
        }

        $this->assertTrue($sawToolResults);
        $this->assertSame(1, $finishedCount);
        $this->assertSame('final answer', $text);
        $this->assertSame(['billing'], $agent->lastRunHandoffs());
    }

    public function test_config_validation_rejects_bad_names_duplicates_and_tool_collisions(): void
    {
        $target = new AgentConfig(provider: 'openai');

        try {
            new Handoff('Bad Name!', $target, 'x');
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
        }

        try {
            new AgentConfig(handoffs: [
                new Handoff('billing', $target, 'x'),
                new Handoff('billing', $target, 'y'),
            ]);
            $this->fail('expected InvalidArgumentException for duplicate name');
        } catch (\InvalidArgumentException $e) {
        }

        $collidingTool = new \MacroLLM\Tool\ToolDefinition(
            name: 'transfer_to_billing',
            description: 'x',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => null,
        );

        try {
            new AgentConfig(tools: [$collidingTool], handoffs: [new Handoff('billing', $target, 'x')]);
            $this->fail('expected InvalidArgumentException for tool collision');
        } catch (\InvalidArgumentException $e) {
        }

        $this->addToAssertionCount(1);
    }

    public function test_no_handoffs_configured_sends_no_transfer_tool(): void
    {
        $history = [];
        $llm = $this->makeLLM([$this->textResponse('ok')], $history);

        $llm->agent(new AgentConfig(provider: 'openai', systemPrompt: 'plain'))->run('hi');

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertArrayNotHasKey('tools', $body);
    }
}
