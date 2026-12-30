<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Contract\ImageProviderInterface;
use MacroLLM\Contract\AudioProviderInterface;
use MacroLLM\Contract\RerankingProviderInterface;
use MacroLLM\Exception\StructuredOutputUnsupportedException;
use MacroLLM\Exception\UnsupportedMediaException;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for AnthropicProvider: toResponse(), parseStreamEvent(), toPayload(),
 * capability interfaces, and auth header shape.
 */
class AnthropicProviderTest extends TestCase
{
    private function makeProvider(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderConfig(
            apiKey: 'sk-ant-test',
            defaultModel: 'claude-sonnet-4-5',
        ));
    }

    // ── toResponse: basic text ─────────────────────────────────────────────

    // ── Structured output: native output_config.format (T0 — the forced-tool approach 400s on current Claude) ──

    public function testToPayloadEmitsNativeOutputConfigFormat(): void
    {
        $provider = $this->makeProvider();
        $format = ResponseFormat::jsonSchema('person', [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ]);

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Extract the person')],
            responseFormat: $format,
        ));

        $this->assertArrayNotHasKey('tool_choice', $payload);
        $this->assertArrayNotHasKey('tools', $payload);
        $this->assertSame('json_schema', $payload['output_config']['format']['type']);
        $this->assertSame('string', $payload['output_config']['format']['schema']['properties']['name']['type']);
        $this->assertSame(['name'], $payload['output_config']['format']['schema']['required']);
    }

    public function testToPayloadLeavesCallersToolsUntouchedAndForcesNoChoice(): void
    {
        $provider = $this->makeProvider();
        $format = ResponseFormat::jsonSchema('person', [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ]);

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Extract')],
            tools: [new ToolDefinition('lookup', 'Looks something up', ['type' => 'object'], fn () => null)],
            responseFormat: $format,
        ));

        $this->assertCount(1, $payload['tools']);
        $this->assertSame('lookup', $payload['tools'][0]['name']);
        $this->assertArrayNotHasKey('tool_choice', $payload);
        $this->assertSame('json_schema', $payload['output_config']['format']['type']);
    }

    public function testToPayloadMergesStructuredOutputFormatWithReasoningEffort(): void
    {
        $provider = $this->makeProvider();
        $format = ResponseFormat::jsonSchema('person', [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ]);

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Extract')],
            responseFormat: $format,
            options: new \MacroLLM\Message\GenerationOptions(reasoningEffort: 'high'),
        ));

        $this->assertSame('high', $payload['output_config']['effort']);
        $this->assertSame('json_schema', $payload['output_config']['format']['type']);
    }

    /**
     * Anthropic documents no schema-less JSON mode for `output_config.format`, so `json()` cannot be honoured.
     * Refusing beats sending a request whose constraint does not exist.
     */
    public function testToPayloadRefusesSchemaLessJsonMode(): void
    {
        $provider = $this->makeProvider();

        try {
            $provider->toPayload(new InternalRequest(
                messages: [InternalMessage::user('Give me JSON')],
                responseFormat: ResponseFormat::json(),
            ));
            $this->fail('Expected a StructuredOutputUnsupportedException.');
        } catch (StructuredOutputUnsupportedException $e) {
            $this->assertSame('anthropic', $e->providerName);
            $this->assertSame('no_such_mode', $e->reason);
        }
    }

    /**
     * Structured output is now native `output_config.format`, carrying no forced tool, so a caller tool named
     * `structured_output` no longer collides with anything and must be sent untouched.
     */
    public function testToPayloadNoLongerReservesTheOldToolName(): void
    {
        $provider = $this->makeProvider();

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Extract')],
            tools: [new ToolDefinition('structured_output', 'A caller tool, not reserved anymore', ['type' => 'object'], fn () => null)],
            responseFormat: ResponseFormat::jsonSchema('person', [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string']],
                'required' => ['name'],
            ]),
        ));

        $this->assertCount(1, $payload['tools']);
        $this->assertSame('structured_output', $payload['tools'][0]['name']);
        $this->assertArrayNotHasKey('tool_choice', $payload);
    }

    /**
     * Native structured output answers arrive in the ordinary text content block, not as a tool_use — so
     * `toResponse()` needs no special unwrapping and the finish reason is whatever the provider reports.
     */
    public function testNativeStructuredOutputArrivesAsOrdinaryTextContent(): void
    {
        $provider = $this->makeProvider();

        $response = $provider->toResponse([
            'id' => 'msg_1',
            'content' => [
                ['type' => 'text', 'text' => '{"name":"Ada"}'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 5, 'output_tokens' => 7],
        ]);

        $this->assertSame('{"name":"Ada"}', $response->content);
        $this->assertSame(FinishReason::Stop, $response->finishReason);
        $this->assertSame([], $response->toolCalls);
    }

    public function testAnOrdinaryToolUseIsStillAToolCall(): void
    {
        $provider = $this->makeProvider();

        $response = $provider->toResponse([
            'id' => 'msg_2',
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'lookup', 'input' => ['q' => 'x']],
            ],
            'stop_reason' => 'tool_use',
        ]);

        $this->assertNull($response->content);
        $this->assertSame(FinishReason::ToolCalls, $response->finishReason);
        $this->assertCount(1, $response->toolCalls);
        $this->assertSame('lookup', $response->toolCalls[0]->name);
    }

    public function testToResponseParsesTextContent(): void
    {
        $fixture = $this->fixtureJson('anthropic', 'chat-basic');
        $provider = $this->makeProvider();

        $response = $provider->toResponse($fixture);

        $this->assertSame('Hello! I am Claude, an AI assistant.', $response->content);
        $this->assertSame(FinishReason::Stop, $response->finishReason);
        $this->assertEmpty($response->toolCalls);
    }

    public function testToResponseMapsInputOutputTokensToUsage(): void
    {
        $fixture = $this->fixtureJson('anthropic', 'chat-basic');
        $provider = $this->makeProvider();

        $response = $provider->toResponse($fixture);

        // Anthropic: input_tokens → promptTokens, output_tokens → completionTokens
        $this->assertSame(12, $response->usage->promptTokens);
        $this->assertSame(11, $response->usage->completionTokens);
        $this->assertSame(23, $response->usage->totalTokens); // 12 + 11
        $this->assertTrue($response->usage->reported);
    }

    public function testToResponseHandlesMissingUsageMarksUsageNotReported(): void
    {
        $fixture = $this->fixtureJson('anthropic', 'chat-basic');
        unset($fixture['usage']);
        $provider = $this->makeProvider();

        $response = $provider->toResponse($fixture);

        $this->assertSame(0, $response->usage->totalTokens);
        $this->assertFalse($response->usage->reported);
    }

    public function testToResponsePassesExtraFields(): void
    {
        // Build a fixture with an extra field not in the known-keys list
        $fixture = $this->fixtureJson('anthropic', 'chat-basic');
        $fixture['custom_field'] = 'extra_value';

        $provider = $this->makeProvider();
        $response = $provider->toResponse($fixture);

        $this->assertArrayHasKey('custom_field', $response->extra);
    }

    // ── toResponse: tool calls ─────────────────────────────────────────────

    public function testToResponseParsesToolUse(): void
    {
        $fixture = $this->fixtureJson('anthropic', 'chat-tool-call');
        $provider = $this->makeProvider();

        $response = $provider->toResponse($fixture);

        $this->assertNull($response->content);
        $this->assertSame(FinishReason::ToolCalls, $response->finishReason);
        $this->assertCount(1, $response->toolCalls);

        $tc = $response->toolCalls[0];
        $this->assertSame('toolu_abc123', $tc->id);
        $this->assertSame('get_weather', $tc->name);
        $this->assertSame(['city' => 'Buenos Aires'], $tc->arguments);
    }

    // ── toResponse: finish reason / stop_reason mapping ───────────────────

    #[DataProvider('stopReasonProvider')]
    public function testStopReasonMapping(string $raw, FinishReason $expected): void
    {
        $fixture = [
            'content' => [['type' => 'text', 'text' => 'hi']],
            'stop_reason' => $raw,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ];
        $provider = $this->makeProvider();

        $this->assertSame($expected, $provider->toResponse($fixture)->finishReason);
    }

    public static function stopReasonProvider(): array
    {
        return [
            'end_turn'      => ['end_turn', FinishReason::Stop],
            'tool_use'      => ['tool_use', FinishReason::ToolCalls],
            'max_tokens'    => ['max_tokens', FinishReason::Length],
            'stop_sequence' => ['stop_sequence', FinishReason::Stop],
            'unknown'       => ['other', FinishReason::Stop],
        ];
    }

    // ── parseStreamEvent ──────────────────────────────────────────────────

    public function testParseStreamEventContentBlockDeltaReturnsDelta(): void
    {
        $provider = $this->makeProvider();
        $raw = 'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Hello"}}';

        $chunk = $provider->parseStreamEvent($raw, 0);

        $this->assertNotNull($chunk);
        $this->assertSame('Hello', $chunk->delta);
        $this->assertFalse($chunk->finished);
    }

    public function testParseStreamEventMessageDeltaReturnsFinished(): void
    {
        $provider = $this->makeProvider();
        $raw = 'data: {"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":2}}';

        $chunk = $provider->parseStreamEvent($raw, 0);

        $this->assertNotNull($chunk);
        $this->assertTrue($chunk->finished);
    }

    public function testParseStreamEventMessageStopReturnsFinished(): void
    {
        $provider = $this->makeProvider();

        $chunk = $provider->parseStreamEvent('event: message_stop', 0);

        $this->assertNotNull($chunk);
        $this->assertTrue($chunk->finished);
    }

    public function testParseStreamEventNonDataLineReturnsNull(): void
    {
        $provider = $this->makeProvider();

        $this->assertNull($provider->parseStreamEvent('event: message_start', 0));
        $this->assertNull($provider->parseStreamEvent('', 0));
    }

    public function testParseStreamEventUnknownDataTypeReturnsNull(): void
    {
        $provider = $this->makeProvider();
        $raw = 'data: {"type":"ping"}';

        // ping type is not handled — returns null
        $this->assertNull($provider->parseStreamEvent($raw, 0));
    }

    /**
     * With native `output_config.format`, a structured-output response streams its JSON as ordinary
     * `text_delta` content — not as `input_json_delta` on a synthetic tool, which was the old wire shape.
     */
    public function testParseStreamEventStructuredOutputArrivesAsTextDelta(): void
    {
        $provider = $this->makeProvider();
        $raw = 'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"{\"name\":\"Ada\"}"}}';

        $chunk = $provider->parseStreamEvent($raw, 0);

        $this->assertSame('{"name":"Ada"}', $chunk->delta);
        $this->assertSame([], $chunk->toolCallDeltas);
    }

    // ── toPayload: tool definitions ────────────────────────────────────────

    public function testToPayloadMapsToolsWithInputSchema(): void
    {
        $provider = $this->makeProvider();
        $tool = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            callable: fn($a) => 'sunny',
        );

        $request = new InternalRequest(
            messages: [InternalMessage::user('Weather?')],
            tools: [$tool],
        );

        $payload = $provider->toPayload($request);

        $this->assertArrayHasKey('tools', $payload);
        $mapped = $payload['tools'][0];
        // Anthropic uses 'input_schema' not 'parameters'
        $this->assertSame('get_weather', $mapped['name']);
        $this->assertArrayHasKey('input_schema', $mapped);
        $this->assertArrayNotHasKey('parameters', $mapped);
    }

    // ── toPayload: system prompt ───────────────────────────────────────────

    public function testToPayloadExcludesSystemFromMessages(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::system('Be helpful'),
            InternalMessage::user('Hello'),
        ]);

        $payload = $provider->toPayload($request);

        $this->assertArrayHasKey('system', $payload);
        $this->assertSame('Be helpful', $payload['system']);
        // Messages should only contain non-system messages
        $this->assertCount(1, $payload['messages']);
        $this->assertSame('user', $payload['messages'][0]['role']);
    }

    // ── toPayload: this provider has no response_format field, ever ────────

    /**
     * Replaces `testToPayloadIgnoresResponseFormat`, which asserted the absence of a key this provider never
     * emits — so it passed whether or not the feature existed, and it pinned the REMOVED defect as expected
     * behaviour. An independent verification caught it. This version pins something that can actually fail: a
     * caller who asked for nothing must not be silently forced into a tool.
     */
    public function testToPayloadWithoutAResponseFormatForcesNothing(): void
    {
        $provider = $this->makeProvider();

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Just answer')],
        ));

        $this->assertArrayNotHasKey('tool_choice', $payload);
        $this->assertArrayNotHasKey('tools', $payload);
        $this->assertArrayNotHasKey('response_format', $payload, 'this provider has no such field, ever');
    }

    /** A caller who brought their own tools must not be silently forced onto one of them. */
    public function testToPayloadWithCallerToolsForcesNothingEither(): void
    {
        $provider = $this->makeProvider();

        $payload = $provider->toPayload(new InternalRequest(
            messages: [InternalMessage::user('Look it up')],
            tools: [new ToolDefinition('lookup', 'Looks something up', ['type' => 'object'], fn () => null)],
        ));

        $this->assertArrayHasKey('tools', $payload);
        $this->assertArrayNotHasKey('tool_choice', $payload);
    }

    // ── toPayload: multimodal ──────────────────────────────────────────────

    public function testToPayloadMultimodalBase64UsesAnthropicSourceShape(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::text('What is this?'),
                ContentPart::imageBase64('iVBORw0KGgo=', 'image/png'),
            ),
        ]);

        $payload = $provider->toPayload($request);
        $content = $payload['messages'][0]['content'];

        // Text part
        $this->assertSame('text', $content[0]['type']);
        // Image part: Anthropic uses source.type = 'base64'
        $this->assertSame('image', $content[1]['type']);
        $this->assertSame('base64', $content[1]['source']['type']);
        $this->assertSame('image/png', $content[1]['source']['media_type']);
        $this->assertSame('iVBORw0KGgo=', $content[1]['source']['data']);
    }

    public function testToPayloadMultimodalUrlUsesAnthropicUrlShape(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::text('Describe this'),
                ContentPart::imageUrl('https://example.com/img.jpg'),
            ),
        ]);

        $payload = $provider->toPayload($request);
        $content = $payload['messages'][0]['content'];

        $this->assertSame('image', $content[1]['type']);
        $this->assertSame('url', $content[1]['source']['type']);
        $this->assertSame('https://example.com/img.jpg', $content[1]['source']['url']);
    }

    public function testToPayloadImageMediaFromUrlUsesUrlSource(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::userWithParts(ContentPart::image(MediaFile::fromUrl('https://example.com/a.png'))),
        ]);

        $content = $provider->toPayload($request)['messages'][0]['content'];

        $this->assertSame('image', $content[0]['type']);
        $this->assertSame('url', $content[0]['source']['type']);
        $this->assertSame('https://example.com/a.png', $content[0]['source']['url']);
    }

    public function testToPayloadImageMediaFromBase64UsesBase64Source(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::userWithParts(ContentPart::image(MediaFile::fromBase64('iVBORw0KGgo=', 'image/png'))),
        ]);

        $content = $provider->toPayload($request)['messages'][0]['content'];

        $this->assertSame('image', $content[0]['type']);
        $this->assertSame('base64', $content[0]['source']['type']);
        $this->assertSame('image/png', $content[0]['source']['media_type']);
        $this->assertSame('iVBORw0KGgo=', $content[0]['source']['data']);
    }

    public function testToPayloadAudioMediaThrowsBeforeSending(): void
    {
        $provider = $this->makeProvider();
        $request = new InternalRequest([
            InternalMessage::userWithParts(ContentPart::audio(MediaFile::fromBase64(base64_encode('wav'), 'audio/wav'))),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $this->expectExceptionMessage('does not support audio input');
        $provider->toPayload($request);
    }

    // ── Capability interfaces ─────────────────────────────────────────────

    public function testAnthropicDoesNotImplementSpecialCapabilities(): void
    {
        $p = $this->makeProvider();

        $this->assertNotInstanceOf(EmbeddingProviderInterface::class, $p);
        $this->assertNotInstanceOf(ImageProviderInterface::class, $p);
        $this->assertNotInstanceOf(AudioProviderInterface::class, $p);
        $this->assertNotInstanceOf(RerankingProviderInterface::class, $p);
    }

    // ── Headers ─────────────────────────────────────────────────────────────

    public function testHeadersUseXApiKey(): void
    {
        $provider = $this->makeProvider();
        $headers = $provider->headers();

        $this->assertArrayHasKey('x-api-key', $headers);
        $this->assertSame('sk-ant-test', $headers['x-api-key']);
        $this->assertArrayHasKey('anthropic-version', $headers);
        $this->assertArrayNotHasKey('Authorization', $headers);
    }

    // ── Identity ─────────────────────────────────────────────────────────

    public function testName(): void
    {
        $this->assertSame('anthropic', $this->makeProvider()->name());
    }

    public function testEndpointPath(): void
    {
        $this->assertSame('/messages', $this->makeProvider()->endpointPath());
    }

    /**
     * Parallel tool calls: every tool_result must be in the ONE user message right after the assistant's
     * tool_use blocks. Sent as two user messages, DeepSeek's Anthropic endpoint answered (live, 2026-12-28)
     * HTTP 400 "tool_use ids were found without tool_result blocks immediately after".
     */
    public function test_results_of_parallel_tool_calls_travel_in_one_user_message(): void
    {
        $provider = new \MacroLLM\Provider\AnthropicProvider(\MacroLLM\Config\Config::fromArray([
            'providers' => ['anthropic' => ['api_key' => 'k', 'default_model' => 'claude-sonnet-5-6']],
        ])->provider('anthropic'));
        $messages = [
            \MacroLLM\Message\InternalMessage::user('Weather in A and B?'),
            \MacroLLM\Message\InternalMessage::assistant(null, [
                new \MacroLLM\Tool\ToolCall('c1', 'get_weather', ['city' => 'A']),
                new \MacroLLM\Tool\ToolCall('c2', 'get_weather', ['city' => 'B']),
            ]),
            \MacroLLM\Message\InternalMessage::tool(\MacroLLM\Tool\ToolResult::ok('c1', 'get_weather', 'sunny')),
            \MacroLLM\Message\InternalMessage::tool(\MacroLLM\Tool\ToolResult::ok('c2', 'get_weather', 'rain')),
            \MacroLLM\Message\InternalMessage::user('And tomorrow?'),
        ];

        $wire = $provider->toPayload(new \MacroLLM\Message\InternalRequest($messages))['messages'];

        $this->assertCount(4, $wire);
        $this->assertSame('user', $wire[2]['role']);
        $this->assertSame(
            [['tool_result', 'c1', 'sunny'], ['tool_result', 'c2', 'rain']],
            array_map(fn (array $b) => [$b['type'], $b['tool_use_id'], $b['content']], $wire[2]['content']),
        );
        $this->assertSame(['role' => 'user', 'content' => 'And tomorrow?'], $wire[3]);
    }
}
