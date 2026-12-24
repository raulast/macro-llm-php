<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\GuardrailTrippedException;
use MacroLLM\Guardrail\CallbackGuardrail;
use MacroLLM\Guardrail\GuardrailInput;
use MacroLLM\Guardrail\GuardrailResult;
use MacroLLM\MacroLLM;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

final class AgentStreamGuardrailTest extends TestCase
{
    private function sseText(string ...$deltas): string
    {
        $events = [];
        foreach ($deltas as $delta) {
            $events[] = 'data: {"choices":[{"delta":{"content":' . json_encode($delta) . '},"finish_reason":null}]}';
        }
        $events[] = 'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}';
        $events[] = 'data: [DONE]';

        return implode("\n\n", $events) . "\n\n";
    }

    private function sseResponse(string $sse): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], $sse);
    }

    /** @param list<Response> $queue @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $providerConfig = new ProviderConfig(apiKey: 'test-key', defaultModel: 'gpt-4o', baseUrl: 'http://fake-openai.test');
        $config = new Config(providers: ['openai' => $providerConfig], defaultProvider: 'openai');
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));

        return new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack);
    }

    public function test_input_trip_yields_nothing_and_sends_no_request(): void
    {
        $history = [];
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('hi'))], $history);
        $guardrail = new CallbackGuardrail('block', fn () => GuardrailResult::trip('blocked'));

        $agent = $llm->agent(new AgentConfig(provider: 'openai', inputGuardrails: [$guardrail]));

        $yielded = [];
        try {
            foreach ($agent->stream('hello') as $chunk) {
                $yielded[] = $chunk;
            }
            $this->fail('expected GuardrailTrippedException');
        } catch (GuardrailTrippedException $e) {
            $this->assertSame('block', $e->guardrailName);
        }

        $this->assertSame([], $yielded);
        $this->assertCount(0, $history);
    }

    public function test_output_trip_after_deltas_throws_at_the_end(): void
    {
        $history = [];
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('forbidden', ' content'))], $history);
        $guardrail = new CallbackGuardrail('block-output', fn (GuardrailInput $in) => GuardrailResult::trip('bad output'));

        $agent = $llm->agent(new AgentConfig(provider: 'openai', outputGuardrails: [$guardrail]));

        $deltas = [];
        $threw = false;
        try {
            foreach ($agent->stream('hello') as $chunk) {
                if ($chunk->delta !== '') {
                    $deltas[] = $chunk->delta;
                }
            }
        } catch (GuardrailTrippedException $e) {
            $threw = true;
            $this->assertSame('block-output', $e->guardrailName);
        }

        $this->assertTrue($threw);
        $this->assertSame(['forbidden', ' content'], $deltas);
    }
}
