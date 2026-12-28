<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Message\Citation;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\Usage;
use MacroLLM\Message\WebSearch;
use MacroLLM\Pricing\CostCalculator;
use MacroLLM\Pricing\DefaultPrices;
use MacroLLM\Pricing\PriceTable;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Tests\TestCase;

/**
 * T4/S4: server-side web search (Anthropic web_search_20250305, Gemini google_search).
 */
final class WebSearchTest extends TestCase
{
    private function anthropic(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-4-5'));
    }

    private function gemini(): GeminiProvider
    {
        return new GeminiProvider(new ProviderConfig(apiKey: 'g-test', defaultModel: 'gemini-2.5-flash'));
    }

    // ── WebSearch validation ──────────────────────────────────────────────

    public function test_web_search_rejects_both_allowed_and_blocked_domains(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        new WebSearch(allowedDomains: ['a.com'], blockedDomains: ['b.com']);
    }

    public function test_web_search_rejects_max_uses_below_one(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        new WebSearch(maxUses: 0);
    }

    public function test_web_search_rejects_user_location_with_no_known_keys(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        new WebSearch(userLocation: ['planet' => 'Earth']);
    }

    public function test_web_search_accepts_valid_construction(): void
    {
        $ws = new WebSearch(maxUses: 5, allowedDomains: ['example.com'], userLocation: ['city' => 'Rosario']);
        $this->assertSame(5, $ws->maxUses);
        $this->assertSame(['example.com'], $ws->allowedDomains);
    }

    // ── Anthropic payload ────────────────────────────────────────────────

    public function test_anthropic_minimal_web_search_tool_payload(): void
    {
        $request = new InternalRequest(
            [InternalMessage::user('search something')],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $payload = $this->anthropic()->toPayload($request);

        $this->assertSame([
            ['type' => 'web_search_20250305', 'name' => 'web_search'],
        ], $payload['tools']);
    }

    public function test_anthropic_full_web_search_tool_payload(): void
    {
        $request = new InternalRequest(
            [InternalMessage::user('search something')],
            options: new GenerationOptions(webSearch: new WebSearch(
                maxUses: 5,
                allowedDomains: ['example.com', 'wikipedia.org'],
                userLocation: ['city' => 'Rosario', 'country' => 'AR', 'timezone' => 'America/Argentina/Buenos_Aires'],
            )),
        );

        $payload = $this->anthropic()->toPayload($request);

        $this->assertSame([[
            'type' => 'web_search_20250305',
            'name' => 'web_search',
            'max_uses' => 5,
            'allowed_domains' => ['example.com', 'wikipedia.org'],
            'user_location' => [
                'type' => 'approximate',
                'city' => 'Rosario',
                'country' => 'AR',
                'timezone' => 'America/Argentina/Buenos_Aires',
            ],
        ]], $payload['tools']);
    }

    public function test_anthropic_web_search_tool_appended_after_regular_tools(): void
    {
        $tool = new \MacroLLM\Tool\ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $args) => null,
        );

        $request = new InternalRequest(
            [InternalMessage::user('hi')],
            tools: [$tool],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $payload = $this->anthropic()->toPayload($request);

        $this->assertCount(2, $payload['tools']);
        $this->assertSame('get_weather', $payload['tools'][0]['name']);
        $this->assertSame('web_search', $payload['tools'][1]['name']);
    }

    public function test_no_options_payload_byte_identical_without_web_search(): void
    {
        $request = new InternalRequest([InternalMessage::user('hi')]);
        $payload = $this->anthropic()->toPayload($request);
        $this->assertArrayNotHasKey('tools', $payload);
    }

    // ── Anthropic response parsing ───────────────────────────────────────

    private function anthropicFixtureWithServerTools(): array
    {
        return [
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'weather Rosario']],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_1',
                    'content' => [
                        ['type' => 'web_search_result', 'url' => 'https://example.com/w', 'title' => 'Weather', 'encrypted_content' => 'enc-abc', 'page_age' => 'today'],
                    ],
                ],
                [
                    'type' => 'text',
                    'text' => 'It is sunny.',
                    'citations' => [[
                        'type' => 'web_search_result_location',
                        'url' => 'https://example.com/w',
                        'title' => 'Weather',
                        'encrypted_index' => 'enc-idx',
                        'cited_text' => 'sunny',
                    ]],
                ],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 20, 'output_tokens' => 10, 'server_tool_use' => ['web_search_requests' => 3]],
        ];
    }

    public function test_anthropic_response_parses_citation_url_and_title(): void
    {
        $response = $this->anthropic()->toResponse($this->anthropicFixtureWithServerTools());

        $this->assertCount(1, $response->citations);
        $citation = $response->citations[0];
        $this->assertInstanceOf(Citation::class, $citation);
        $this->assertSame('web_search_result_location', $citation->type);
        $this->assertSame('https://example.com/w', $citation->url);
        $this->assertSame('Weather', $citation->title);
        $this->assertSame('sunny', $citation->citedText);
        $this->assertSame('enc-idx', $citation->raw['encrypted_index']);
    }

    public function test_anthropic_response_usage_carries_web_search_requests(): void
    {
        $response = $this->anthropic()->toResponse($this->anthropicFixtureWithServerTools());
        $this->assertSame(3, $response->usage->webSearchRequests);
    }

    public function test_anthropic_response_keeps_server_tool_blocks_in_provider_state_in_order(): void
    {
        $response = $this->anthropic()->toResponse($this->anthropicFixtureWithServerTools());

        $this->assertSame([
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'weather Rosario']],
            [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srvtoolu_1',
                'content' => [
                    ['type' => 'web_search_result', 'url' => 'https://example.com/w', 'title' => 'Weather', 'encrypted_content' => 'enc-abc', 'page_age' => 'today'],
                ],
            ],
        ], $response->providerState['anthropic']);
    }

    public function test_anthropic_response_does_not_turn_server_tool_use_into_a_tool_call(): void
    {
        $response = $this->anthropic()->toResponse($this->anthropicFixtureWithServerTools());
        $this->assertSame([], $response->toolCalls);
        $this->assertFalse($response->hasToolCalls());
    }

    public function test_anthropic_cost_includes_ten_dollars_per_thousand_searches(): void
    {
        $calculator = new CostCalculator(PriceTable::defaults());
        $usage = new Usage(promptTokens: 1000, completionTokens: 100, webSearchRequests: 1);
        $cost = $calculator->forResponse('anthropic', 'claude-sonnet-5-5', $usage);

        $this->assertNotNull($cost);
        $this->assertEqualsWithDelta(0.01, $cost->toolCost, 0.000001);
    }

    // ── Anthropic stream assembly ────────────────────────────────────────

    public function test_anthropic_stream_assembles_whole_server_tool_use_block(): void
    {
        $provider = $this->anthropic();

        $chunk = $provider->parseStreamEvent(
            'data: ' . json_encode([
                'type' => 'content_block_start',
                'index' => 0,
                'content_block' => ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'weather Rosario']],
            ]),
            0,
        );

        $this->assertNotNull($chunk->providerStateFragment);
        $this->assertSame('server_tool_use', $chunk->providerStateFragment['anthropicStart']['block']['type']);
        $this->assertSame(0, $chunk->providerStateFragment['anthropicStart']['index']);
    }

    public function test_anthropic_stream_assembles_whole_web_search_tool_result_block(): void
    {
        $provider = $this->anthropic();

        $block = [
            'type' => 'web_search_tool_result',
            'tool_use_id' => 'srvtoolu_1',
            'content' => [['type' => 'web_search_result', 'url' => 'https://example.com', 'title' => 'T', 'encrypted_content' => 'enc']],
        ];

        $chunk = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 1, 'content_block' => $block]),
            1,
        );

        $this->assertSame($block, $chunk->providerStateFragment['anthropicStart']['block']);
    }

    // ── Gemini payload ───────────────────────────────────────────────────

    public function test_gemini_google_search_tool_payload(): void
    {
        $request = new InternalRequest(
            [InternalMessage::user('search')],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $payload = $this->gemini()->toPayload($request);

        $this->assertEquals(['google_search' => (object) []], $payload['tools'][0]);
    }

    public function test_gemini_google_search_alongside_function_declarations(): void
    {
        $tool = new \MacroLLM\Tool\ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $args) => null,
        );

        $request = new InternalRequest(
            [InternalMessage::user('search')],
            tools: [$tool],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $payload = $this->gemini()->toPayload($request);

        $this->assertCount(2, $payload['tools']);
        $this->assertArrayHasKey('functionDeclarations', $payload['tools'][0]);
        $this->assertEquals(['google_search' => (object) []], $payload['tools'][1]);
    }

    // ── Gemini groundingMetadata parsing (L4 example) ───────────────────

    public function test_gemini_parses_grounding_metadata_with_exact_offsets_and_chunk_mapping(): void
    {
        $fixture = [
            'candidates' => [[
                'content' => ['parts' => [['text' => 'Rosario is in Argentina. It has a river.']]],
                'finishReason' => 'STOP',
                'groundingMetadata' => [
                    'webSearchQueries' => ['where is Rosario'],
                    'searchEntryPoint' => ['renderedContent' => '<div>suggestions</div>'],
                    'groundingChunks' => [
                        ['web' => ['uri' => 'https://example.com/rosario', 'title' => 'Rosario']],
                        ['web' => ['uri' => 'https://example.com/river', 'title' => 'Parana river']],
                    ],
                    'groundingSupports' => [
                        [
                            'segment' => ['startIndex' => 0, 'endIndex' => 24, 'text' => 'Rosario is in Argentina.'],
                            'groundingChunkIndices' => [0],
                        ],
                        [
                            'segment' => ['startIndex' => 25, 'endIndex' => 41, 'text' => 'It has a river.'],
                            'groundingChunkIndices' => [1],
                        ],
                    ],
                ],
            ]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 12, 'totalTokenCount' => 22],
        ];

        $response = $this->gemini()->toResponse($fixture);

        $this->assertCount(2, $response->citations);
        $this->assertSame('web_grounding', $response->citations[0]->type);
        $this->assertSame(0, $response->citations[0]->contentStart);
        $this->assertSame(24, $response->citations[0]->contentEnd);
        $this->assertSame('https://example.com/rosario', $response->citations[0]->url);
        $this->assertSame('Rosario', $response->citations[0]->title);
        $this->assertSame(25, $response->citations[1]->contentStart);
        $this->assertSame(41, $response->citations[1]->contentEnd);
        $this->assertSame('https://example.com/river', $response->citations[1]->url);

        $this->assertNotNull($response->grounding);
        $this->assertSame(['where is Rosario'], $response->grounding['queries']);
        $this->assertSame('<div>suggestions</div>', $response->grounding['renderedContent']);
    }

    public function test_gemini_response_without_grounding_metadata_has_null_grounding(): void
    {
        $fixture = ['candidates' => [['content' => ['parts' => [['text' => 'hi']]], 'finishReason' => 'STOP']]];
        $response = $this->gemini()->toResponse($fixture);
        $this->assertNull($response->grounding);
        $this->assertSame([], $response->citations);
    }

    // ── OpenAI-compatible / Ollama / Cohere rejection ───────────────────

    public function test_ollama_rejects_web_search_before_sending(): void
    {
        $provider = new OllamaProvider(new ProviderConfig(apiKey: null, defaultModel: 'qwen3:0.6b'));
        $request = new InternalRequest(
            [InternalMessage::user('hi')],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($request);
    }

    public function test_cohere_rejects_web_search_before_sending(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'cohere-key', defaultModel: 'command-r-plus'));
        $request = new InternalRequest(
            [InternalMessage::user('hi')],
            options: new GenerationOptions(webSearch: new WebSearch()),
        );

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($request);
    }
}
