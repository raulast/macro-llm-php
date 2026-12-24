<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Frontend;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Frontend\UiMessageStream;
use MacroLLM\MacroLLM;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/** T6 — S6: Vercel AI SDK UI message stream protocol. */
final class UiMessageStreamTest extends TestCase
{
    private const ALLOWED_TYPES = [
        'start', 'start-step', 'finish-step', 'finish',
        'text-start', 'text-delta', 'text-end',
        'tool-input-start', 'tool-input-delta', 'tool-input-available', 'tool-output-available',
        'error',
    ];

    private function sseText(string ...$deltas): string
    {
        $events = [];
        foreach ($deltas as $delta) {
            $events[] = 'data: {"choices":[{"delta":{"content":' . json_encode($delta) . '},"finish_reason":null}]}';
        }
        $events[] = 'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":10,"completion_tokens":5,"total_tokens":15}}';
        $events[] = 'data: [DONE]';

        return implode("\n\n", $events) . "\n\n";
    }

    private function sseToolCall(string $name, array $args, string $id = 'tc_1'): string
    {
        return implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"' . $id . '","function":{"name":"' . $name . '","arguments":' . json_encode(json_encode($args ?: new \stdClass())) . '}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";
    }

    private function sseResponse(string $sse): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], $sse);
    }

    private function makeLLM(array $guzzleQueue): MacroLLM
    {
        $tools = new ToolRegistry();
        $skills = new SkillRegistry($tools);
        $stack = HandlerStack::create(new MockHandler($guzzleQueue));

        $providerConfig = new ProviderConfig(apiKey: 'test-key', defaultModel: 'gpt-4o', baseUrl: 'http://fake-openai.test');
        $config = new Config(providers: ['openai' => $providerConfig], defaultProvider: 'openai');
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));

        return new MacroLLM($config, $providers, $tools, $skills, httpHandlerFactory: fn () => $stack);
    }

    /** @return array<int, array<string, mixed>|string> decoded parts, '[DONE]' as a bare string */
    private function collectParts(UiMessageStream $uiStream): array
    {
        $out = [];
        foreach ($uiStream->parts() as $line) {
            $this->assertStringStartsWith('data: ', $line, 'every line must be an SSE data line');
            $this->assertStringEndsWith("\n\n", $line);
            $payload = substr($line, 6, -2);

            if ($payload === '[DONE]') {
                $out[] = '[DONE]';
                continue;
            }

            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $this->assertContains($decoded['type'], self::ALLOWED_TYPES, "unknown part type: {$decoded['type']}");
            $out[] = $decoded;
        }

        return $out;
    }

    /** @param array<int, array<string, mixed>|string> $parts */
    private function types(array $parts): array
    {
        return array_map(fn ($p) => is_array($p) ? $p['type'] : $p, $parts);
    }

    public function test_plain_text_answer_sequence(): void
    {
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('Hello', ' world'))]);
        $ui = UiMessageStream::fromStream($llm, new \MacroLLM\Message\InternalRequest(
            messages: [\MacroLLM\Message\InternalMessage::user('hi')],
        ));

        $parts = $this->collectParts($ui);

        $this->assertSame(
            ['start', 'start-step', 'text-start', 'text-delta', 'text-delta', 'text-end', 'finish-step', 'finish', '[DONE]'],
            $this->types($parts),
        );

        $this->assertSame('Hello', $parts[3]['delta']);
        $this->assertSame(' world', $parts[4]['delta']);
        $this->assertSame($parts[2]['id'], $parts[5]['id']); // text block id matches across start/delta/end
    }

    public function test_a_handoff_through_agent_streams_the_transfer_then_the_targets_text(): void
    {
        $billing = new AgentConfig(provider: 'openai', systemPrompt: 'billing');
        $triage = new AgentConfig(
            provider: 'openai',
            systemPrompt: 'triage',
            handoffs: [new \MacroLLM\Agent\Handoff('billing', $billing, 'Transfer to billing.')],
        );

        $llm = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('transfer_to_billing', [])),
            $this->sseResponse($this->sseText('Refund issued.')),
        ]);

        $agent = $llm->agent($triage);
        $ui = UiMessageStream::fromAgent($agent, 'I need a refund.');

        $parts = $this->collectParts($ui);

        $this->assertSame(
            [
                'start', 'start-step',
                'tool-input-start', 'tool-input-delta', 'tool-input-available', 'tool-output-available', 'finish-step',
                'start-step', 'text-start', 'text-delta', 'text-end', 'finish-step', 'finish', '[DONE]',
            ],
            $this->types($parts),
        );

        $this->assertSame('billing', $agent->lastRunHandoffs()[0] ?? null);
    }

    public function test_one_tool_round_through_agent(): void
    {
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            callable: fn (array $args): string => 'sunny, 24C',
        );

        $llm = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('get_weather', ['city' => 'Bogota'])),
            $this->sseResponse($this->sseText('It is sunny.')),
        ]);

        $agent = $llm->agent(new AgentConfig(provider: 'openai', tools: [$toolDef]));
        $ui = UiMessageStream::fromAgent($agent, 'weather in Bogota?');

        $parts = $this->collectParts($ui);

        $this->assertSame(
            [
                'start', 'start-step',
                'tool-input-start', 'tool-input-delta', 'tool-input-available', 'tool-output-available',
                'finish-step',
                'start-step', 'text-start', 'text-delta', 'text-end',
                'finish-step', 'finish', '[DONE]',
            ],
            $this->types($parts),
        );

        $toolStart = $parts[2];
        $this->assertSame('get_weather', $toolStart['toolName']);
        $toolAvailable = $parts[4];
        $this->assertSame($toolStart['toolCallId'], $toolAvailable['toolCallId']);
        $this->assertSame(['city' => 'Bogota'], $toolAvailable['input']);
        $toolOutput = $parts[5];
        $this->assertSame($toolStart['toolCallId'], $toolOutput['toolCallId']);
        $this->assertSame('sunny, 24C', $toolOutput['output']);
    }

    public function test_two_parallel_tool_calls(): void
    {
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            callable: fn (array $args): string => 'sunny for ' . $args['city'],
        );

        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":['
                . '{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Bogota\\"}"}},'
                . '{"index":1,"id":"call_2","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Lima\\"}"}}'
                . ']}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->makeLLM([
            $this->sseResponse($sse),
            $this->sseResponse($this->sseText('Both checked.')),
        ]);

        $agent = $llm->agent(new AgentConfig(provider: 'openai', tools: [$toolDef]));
        $ui = UiMessageStream::fromAgent($agent, 'weather?');

        $parts = $this->collectParts($ui);
        $types = $this->types($parts);

        $this->assertSame('tool-input-start', $types[2]);
        $this->assertSame('tool-input-start', $types[4]);
        $this->assertSame('tool-input-available', $types[6]);
        $this->assertSame('tool-input-available', $types[7]);
        $this->assertSame('tool-output-available', $types[8]);
        $this->assertSame('tool-output-available', $types[9]);
        $this->assertSame('finish-step', $types[10]);

        $ids = array_column(array_filter($parts, fn ($p) => is_array($p) && $p['type'] === 'tool-output-available'), 'toolCallId');
        $this->assertSame(['call_1', 'call_2'], $ids);
    }

    public function test_error_mid_stream_uses_generic_text_by_default(): void
    {
        $chunks = (function (): \Generator {
            yield new StreamChunk(delta: 'partial', index: 0);
            throw new \RuntimeException('leaky internal detail: db password xyz');
        })();

        $parts = $this->collectParts(UiMessageStream::fromChunks($chunks));
        $types = $this->types($parts);

        $this->assertSame(['start', 'start-step', 'text-start', 'text-delta', 'error', '[DONE]'], $types);
        $this->assertSame('An error occurred.', $parts[4]['errorText']);
    }

    public function test_error_mid_stream_opt_in_raw_message(): void
    {
        $chunks = (function (): \Generator {
            yield new StreamChunk(delta: 'x', index: 0);
            throw new \RuntimeException('boom detail');
        })();

        $parts = $this->collectParts(UiMessageStream::fromChunks($chunks, exposeErrorMessage: true));
        $error = $parts[array_search('error', $this->types($parts), true)];

        $this->assertSame('boom detail', $error['errorText']);
    }

    public function test_a_guardrail_trip_becomes_the_generic_error_part(): void
    {
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('forbidden'))]);
        $guardrail = new \MacroLLM\Guardrail\CallbackGuardrail(
            'block-output',
            fn () => \MacroLLM\Guardrail\GuardrailResult::trip('bad output'),
        );
        $agent = $llm->agent(new AgentConfig(provider: 'openai', outputGuardrails: [$guardrail]));

        $parts = $this->collectParts(UiMessageStream::fromAgent($agent, 'hello'));
        $types = $this->types($parts);

        $this->assertContains('error', $types);
        $errorPart = $parts[array_search('error', $types, true)];
        $this->assertSame('An error occurred.', $errorPart['errorText']);
    }

    public function test_finish_metadata_carries_usage_and_cost(): void
    {
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('Hi'))]);
        $ui = UiMessageStream::fromStream($llm, new \MacroLLM\Message\InternalRequest(
            messages: [\MacroLLM\Message\InternalMessage::user('hi')],
        ));

        $parts = $this->collectParts($ui);
        $finish = $parts[array_search('finish', $this->types($parts), true)];

        $this->assertSame('stop', $finish['finishReason']);
        $usage = $finish['messageMetadata']['usage'];
        $this->assertSame(10, $usage['promptTokens']);
        $this->assertSame(5, $usage['completionTokens']);
        $this->assertSame(15, $usage['totalTokens']);
        $this->assertSame('openai', $finish['messageMetadata']['provider']);
        $this->assertArrayHasKey('cost', $finish['messageMetadata']);
    }

    public function test_psr7_response_headers_and_lazy_body(): void
    {
        $produced = 0;
        $chunks = (function () use (&$produced): \Generator {
            foreach (['a', 'b', 'c', 'd', 'e'] as $d) {
                $produced++;
                yield new StreamChunk(delta: $d, index: 0);
            }
            $produced++;
            yield new StreamChunk(delta: '', index: 0, finished: true, response: new \MacroLLM\Message\InternalResponse(
                content: 'abcde',
                finishReason: \MacroLLM\Message\FinishReason::Stop,
            ));
        })();

        $ui = UiMessageStream::fromChunks($chunks);
        $response = $ui->toResponse();

        $this->assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-cache', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('keep-alive', $response->getHeaderLine('Connection'));
        $this->assertSame('v1', $response->getHeaderLine('x-vercel-ai-ui-message-stream'));
        $this->assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));

        $this->assertSame(0, $produced, 'body must not be produced merely by building the response');

        $body = $response->getBody();
        $firstBytes = $body->read(20);

        $this->assertNotSame('', $firstBytes);
        $this->assertLessThan(6, $produced, 'reading a small prefix must not drain the whole generator');

        // Drain the rest.
        while (!$body->eof()) {
            $body->read(4096);
        }

        $this->assertSame(6, $produced);
    }

    public function test_every_part_is_valid_json_line(): void
    {
        $llm = $this->makeLLM([$this->sseResponse($this->sseText('Hi'))]);
        $ui = UiMessageStream::fromStream($llm, new \MacroLLM\Message\InternalRequest(
            messages: [\MacroLLM\Message\InternalMessage::user('hi')],
        ));

        $parts = $this->collectParts($ui); // throws on malformed JSON or unknown type
        $this->assertSame('[DONE]', end($parts));
    }
}
