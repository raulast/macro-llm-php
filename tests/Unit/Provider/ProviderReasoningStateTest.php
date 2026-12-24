<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolCall;

/**
 * T7b: provider reasoning state travels opaquely on InternalMessage::$providerState and is re-emitted
 * unmodified on the next turn's payload.
 */
final class ProviderReasoningStateTest extends TestCase
{
    private function anthropic(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-4-5'));
    }

    private function gemini(): GeminiProvider
    {
        return new GeminiProvider(new ProviderConfig(apiKey: 'test-key', defaultModel: 'gemini-2.0-flash'));
    }

    // ── Anthropic: toResponse extracts blocks in original order ─────────────

    public function test_anthropic_to_response_extracts_thinking_and_redacted_thinking_blocks_in_order(): void
    {
        $response = $this->anthropic()->toResponse([
            'content' => [
                ['type' => 'thinking', 'thinking' => 'let me think', 'signature' => 'sig-1'],
                ['type' => 'redacted_thinking', 'data' => 'enc-data'],
                ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => ['city' => 'Rosario']],
            ],
            'stop_reason' => 'tool_use',
        ]);

        $this->assertSame([
            'anthropic' => [
                ['type' => 'thinking', 'thinking' => 'let me think', 'signature' => 'sig-1'],
                ['type' => 'redacted_thinking', 'data' => 'enc-data'],
            ],
        ], $response->providerState);
    }

    public function test_anthropic_to_response_has_null_provider_state_without_reasoning_blocks(): void
    {
        $response = $this->anthropic()->toResponse([
            'content' => [['type' => 'text', 'text' => 'hi']],
            'stop_reason' => 'end_turn',
        ]);

        $this->assertNull($response->providerState);
    }

    // ── Anthropic: toPayload resends the blocks FIRST, unmodified, in original order ────────────

    public function test_anthropic_to_payload_resends_thinking_and_redacted_thinking_blocks_before_tool_use(): void
    {
        $provider = $this->anthropic();

        $message = InternalMessage::assistant(
            null,
            [new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario'])],
            [
                'anthropic' => [
                    ['type' => 'thinking', 'thinking' => 'let me think', 'signature' => 'sig-1'],
                    ['type' => 'redacted_thinking', 'data' => 'enc-data'],
                ],
            ],
        );

        $payload = $provider->toPayload(new InternalRequest(messages: [
            InternalMessage::user('What is the weather?'),
            $message,
            InternalMessage::tool(\MacroLLM\Tool\ToolResult::ok('tc_1', 'get_weather', 'sunny')),
        ]));

        $assistantMessage = $payload['messages'][1];

        $this->assertEquals([
            ['type' => 'thinking', 'thinking' => 'let me think', 'signature' => 'sig-1'],
            ['type' => 'redacted_thinking', 'data' => 'enc-data'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => (object) ['city' => 'Rosario']],
        ], $assistantMessage['content']);
    }

    /**
     * The edge cases the official rule names: several thinking blocks, a thinking block whose text is empty
     * (display "omitted") but carries a signature, and a turn with thinking, text and tool_use together.
     * Every block must go back unmodified, in order, before the text and the tool_use.
     */
    public function test_anthropic_resends_two_blocks_an_empty_signed_one_and_keeps_text_before_tool_use(): void
    {
        $provider = $this->anthropic();

        $message = InternalMessage::assistant(
            'Checking the weather.',
            [new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario'])],
            [
                'anthropic' => [
                    ['type' => 'thinking', 'thinking' => 'first', 'signature' => 'sig-1'],
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-2'],
                ],
            ],
        );

        $payload = $provider->toPayload(new InternalRequest(messages: [InternalMessage::user('Weather?'), $message]));

        $this->assertEquals([
            ['type' => 'thinking', 'thinking' => 'first', 'signature' => 'sig-1'],
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-2'],
            ['type' => 'text', 'text' => 'Checking the weather.'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => (object) ['city' => 'Rosario']],
        ], $payload['messages'][1]['content']);
    }

    public function test_anthropic_to_payload_without_provider_state_maps_exactly_as_before(): void
    {
        $provider = $this->anthropic();

        $message = InternalMessage::assistant(null, [new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario'])]);

        $payload = $provider->toPayload(new InternalRequest(messages: [$message]));

        $this->assertEquals([
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => (object) ['city' => 'Rosario']],
        ], $payload['messages'][0]['content']);
    }

    public function test_anthropic_ignores_a_gemini_family_provider_state(): void
    {
        $provider = $this->anthropic();

        $message = InternalMessage::assistant(
            'hello',
            [new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario'])],
            ['gemini' => ['functionCalls' => [0 => 'gemini-sig'], 'text' => null]],
        );

        $payload = $provider->toPayload(new InternalRequest(messages: [$message]));

        $this->assertEquals([
            ['type' => 'text', 'text' => 'hello'],
            ['type' => 'tool_use', 'id' => 'tc_1', 'name' => 'get_weather', 'input' => (object) ['city' => 'Rosario']],
        ], $payload['messages'][0]['content']);
    }

    // ── Anthropic: streaming assembles the same state from events ───────────

    public function test_anthropic_stream_events_report_thinking_and_signature_fragments(): void
    {
        $provider = $this->anthropic();

        $start = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]),
            0,
        );
        $this->assertSame(['anthropicStart' => ['index' => 0, 'block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]], $start->providerStateFragment);

        $delta = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'let me think']]),
            1,
        );
        $this->assertSame(['anthropicThinkingDelta' => ['index' => 0, 'text' => 'let me think']], $delta->providerStateFragment);
        $this->assertSame('let me think', $delta->reasoningDelta);

        $sig = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig-1']]),
            2,
        );
        $this->assertSame(['anthropicSignatureDelta' => ['index' => 0, 'signature' => 'sig-1']], $sig->providerStateFragment);

        $redacted = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'redacted_thinking', 'data' => 'enc-data']]),
            3,
        );
        $this->assertSame(['anthropicStart' => ['index' => 1, 'block' => ['type' => 'redacted_thinking', 'data' => 'enc-data']]], $redacted->providerStateFragment);
    }

    public function test_provider_state_accumulator_assembles_anthropic_blocks_in_order(): void
    {
        $acc = new \MacroLLM\Message\ProviderStateAccumulator();
        $acc->anthropicStart(0, ['type' => 'thinking', 'thinking' => '', 'signature' => '']);
        $acc->anthropicThinkingDelta(0, 'let me ');
        $acc->anthropicThinkingDelta(0, 'think');
        $acc->anthropicSignatureDelta(0, 'sig-');
        $acc->anthropicSignatureDelta(0, '1');
        $acc->anthropicStart(1, ['type' => 'redacted_thinking', 'data' => 'enc-data']);

        $this->assertSame([
            'anthropic' => [
                ['type' => 'thinking', 'thinking' => 'let me think', 'signature' => 'sig-1'],
                ['type' => 'redacted_thinking', 'data' => 'enc-data'],
            ],
        ], $acc->toProviderState());
    }

    // ── Gemini: toResponse extracts thoughtSignature per part ────────────────

    public function test_gemini_to_response_extracts_function_call_thought_signature(): void
    {
        $response = $this->gemini()->toResponse([
            'candidates' => [[
                'content' => ['parts' => [
                    ['functionCall' => ['name' => 'get_weather', 'args' => ['city' => 'Rosario']], 'thoughtSignature' => 'gem-sig-0'],
                ]],
                'finishReason' => 'STOP',
            ]],
        ]);

        $this->assertSame(['gemini' => ['functionCalls' => [0 => 'gem-sig-0'], 'text' => null]], $response->providerState);
    }

    public function test_gemini_to_response_has_null_provider_state_without_signatures(): void
    {
        $response = $this->gemini()->toResponse([
            'candidates' => [[
                'content' => ['parts' => [['text' => 'hi']]],
                'finishReason' => 'STOP',
            ]],
        ]);

        $this->assertNull($response->providerState);
    }

    // ── Gemini: toPayload re-attaches thoughtSignature to the matching part ──

    public function test_gemini_to_payload_reattaches_function_call_thought_signature(): void
    {
        $provider = $this->gemini();

        $message = InternalMessage::assistant(
            null,
            [new ToolCall('get_weather_x', 'get_weather', ['city' => 'Rosario'])],
            ['gemini' => ['functionCalls' => [0 => 'gem-sig-0'], 'text' => null]],
        );

        $payload = $provider->toPayload(new InternalRequest(messages: [$message]));

        $this->assertEquals([
            ['functionCall' => ['name' => 'get_weather', 'args' => (object) ['city' => 'Rosario']], 'thoughtSignature' => 'gem-sig-0'],
        ], $payload['contents'][0]['parts']);
    }

    public function test_gemini_to_payload_without_provider_state_maps_exactly_as_before(): void
    {
        $provider = $this->gemini();

        $message = InternalMessage::assistant(null, [new ToolCall('get_weather_x', 'get_weather', ['city' => 'Rosario'])]);

        $payload = $provider->toPayload(new InternalRequest(messages: [$message]));

        $this->assertEquals([
            ['functionCall' => ['name' => 'get_weather', 'args' => (object) ['city' => 'Rosario']]],
        ], $payload['contents'][0]['parts']);
    }

    public function test_gemini_ignores_an_anthropic_family_provider_state(): void
    {
        $provider = $this->gemini();

        $message = InternalMessage::assistant(
            null,
            [new ToolCall('get_weather_x', 'get_weather', ['city' => 'Rosario'])],
            ['anthropic' => [['type' => 'thinking', 'thinking' => 'x', 'signature' => 'y']]],
        );

        $payload = $provider->toPayload(new InternalRequest(messages: [$message]));

        $this->assertEquals([
            ['functionCall' => ['name' => 'get_weather', 'args' => (object) ['city' => 'Rosario']]],
        ], $payload['contents'][0]['parts']);
    }

    // ── Gemini: streaming reports thoughtSignature fragments ────────────────

    public function test_gemini_stream_event_reports_function_call_thought_signature_fragment(): void
    {
        $provider = $this->gemini();

        $chunk = $provider->parseStreamEvent(
            'data: ' . json_encode(['candidates' => [[
                'content' => ['parts' => [
                    ['functionCall' => ['name' => 'get_weather', 'args' => ['city' => 'Rosario']], 'thoughtSignature' => 'gem-sig-0'],
                ]],
                'finishReason' => 'STOP',
            ]]]),
            0,
        );

        $this->assertSame(['geminiFunctionCallSignature' => ['index' => 0, 'signature' => 'gem-sig-0']], $chunk->providerStateFragment);
    }
}
