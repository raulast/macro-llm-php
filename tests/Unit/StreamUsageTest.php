<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Observability\ObservationType;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/** S5/T5b — streamed responses carry the provider's real Usage, so streaming has cost and observed tokens. */
final class StreamUsageTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private function request(): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')]);
    }

    /** @param list<Response> $queue */
    private function llmFor(string $providerName, object $provider, array $queue, array $observations = []): MacroLLM
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(\GuzzleHttp\Middleware::history($this->history));

        $config = Config::fromArray([
            'default_provider' => $providerName,
            'providers' => [$providerName => [
                'api_key' => 'k',
                'default_model' => match ($providerName) {
                    'openai' => 'gpt-4o',
                    'anthropic' => 'claude-sonnet-5-6',
                    'gemini' => 'gemini-2.5-flash-lite',
                    'cohere' => 'command-r',
                },
                'base_url' => "http://{$providerName}.test",
            ]],
        ]);

        $providers = new ProviderRegistry();
        $providers->register($provider);
        $tools = new ToolRegistry();
        $observer = new CallbackObserver(function (Observation $o) use (&$observations): void {
            $observations[] = $o;
            $this->observations[] = $o;
        });

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack, observer: $observer);
    }

    /** @var Observation[] */
    private array $observations = [];

    /** @return StreamChunk[] */
    private function collect(MacroLLM $llm): array
    {
        return iterator_to_array($llm->stream($this->request()), false);
    }

    private function finalResponse(array $chunks): \MacroLLM\Message\InternalResponse
    {
        return end($chunks)->response;
    }

    public function test_openai_compatible_stream_carries_real_usage_and_nonnull_cost(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":10,"completion_tokens":5,"total_tokens":15}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);
        $response = $this->finalResponse($chunks);

        $this->assertSame(10, $response->usage->promptTokens);
        $this->assertSame(5, $response->usage->completionTokens);
        $this->assertSame(15, $response->usage->totalTokens);

        // gpt-4o: 2.50 / 10 per 1M tokens → (10*2.50 + 5*10) / 1_000_000 = 0.000075
        $this->assertNotNull($response->cost);
        $this->assertEqualsWithDelta(0.000075, $response->cost->total, 1e-9);

        $responseObservation = array_values(array_filter($this->observations, fn (Observation $o) => $o->type === ObservationType::Response))[0];
        $this->assertSame(15, $responseObservation->usage->totalTokens);
    }

    public function test_openai_compatible_stream_payload_requests_usage_but_non_stream_payload_does_not(): void
    {
        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $provider = new OpenAIProvider($config->provider('openai'));

        $streamPayload = $provider->toPayload(new InternalRequest(messages: [InternalMessage::user('hi')], stream: true));
        $this->assertTrue($streamPayload['stream_options']['include_usage']);

        $nonStreamPayload = $provider->toPayload(new InternalRequest(messages: [InternalMessage::user('hi')], stream: false));
        $this->assertArrayNotHasKey('stream_options', $nonStreamPayload);
    }

    public function test_usage_only_final_chunk_with_empty_choices_does_not_emit_text_or_break_finish(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[],"usage":{"prompt_tokens":3,"completion_tokens":1,"total_tokens":4}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);
        $response = $this->finalResponse($chunks);

        $this->assertSame('Hi', $response->content);
        $this->assertSame(3, $response->usage->promptTokens);
        $this->assertSame(1, $response->usage->completionTokens);
        $textDeltas = array_filter($chunks, fn (StreamChunk $c) => $c->delta !== '');
        $this->assertSame(['Hi'], array_values(array_map(fn (StreamChunk $c) => $c->delta, $textDeltas)));
    }

    /**
     * The exact sequence Ollama sends (seen live, 2026-12-23): finish_reason arrives on its own event, and the
     * usage comes on a SEPARATE event after it, with empty choices. Reading must not stop at the finish event.
     */
    public function test_usage_on_a_separate_event_after_the_finish_event_is_still_read(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: {"choices":[],"usage":{"prompt_tokens":19,"completion_tokens":12,"total_tokens":31}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertSame('Hi', $response->content);
        $this->assertSame(19, $response->usage->promptTokens);
        $this->assertSame(12, $response->usage->completionTokens);
        $this->assertNotNull($response->cost);
    }

    public function test_anthropic_stream_merges_input_usage_from_message_start_and_output_from_message_delta(): void
    {
        $sse = implode("\n\n", [
            'event: message_start',
            'data: {"type":"message_start","message":{"usage":{"input_tokens":20}}}',
            'event: content_block_delta',
            'data: {"type":"content_block_delta","delta":{"type":"text_delta","text":"Hi"}}',
            'event: message_delta',
            'data: {"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":7}}',
            'event: message_stop',
            'data: {"type":"message_stop"}',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['anthropic' => ['api_key' => 'k', 'default_model' => 'claude-sonnet-5-6']]]);
        $llm = $this->llmFor('anthropic', new AnthropicProvider($config->provider('anthropic')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);
        $response = $this->finalResponse($chunks);

        $this->assertSame(20, $response->usage->promptTokens);
        $this->assertSame(7, $response->usage->completionTokens);
        $this->assertSame(27, $response->usage->totalTokens);

        // claude-sonnet-5-6: 2 / 10 per 1M → (20*2 + 7*10) / 1_000_000 = 0.00011
        $this->assertNotNull($response->cost);
        $this->assertEqualsWithDelta(0.00011, $response->cost->total, 1e-9);
    }

    public function test_gemini_stream_last_usagemetadata_wins(): void
    {
        $sse = implode("\n\n", [
            'data: {"candidates":[{"content":{"parts":[{"text":"Hi"}]}}],"usageMetadata":{"promptTokenCount":8,"candidatesTokenCount":1,"totalTokenCount":9}}',
            'data: {"candidates":[{"content":{"parts":[{"text":" there"}]},"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":8,"candidatesTokenCount":3,"totalTokenCount":11}}',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['gemini' => ['api_key' => 'k', 'default_model' => 'gemini-2.5-flash-lite']]]);
        $llm = $this->llmFor('gemini', new GeminiProvider($config->provider('gemini')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);
        $response = $this->finalResponse($chunks);

        $this->assertSame(8, $response->usage->promptTokens);
        $this->assertSame(3, $response->usage->completionTokens);
        $this->assertSame(11, $response->usage->totalTokens);

        // gemini-2.5-flash-lite: 0.10 / 0.40 per 1M → (8*0.10 + 3*0.40) / 1_000_000 = 0.0000020
        $this->assertNotNull($response->cost);
        $this->assertEqualsWithDelta(0.000002, $response->cost->total, 1e-9);
    }

    public function test_cohere_stream_usage_from_message_end(): void
    {
        $sse = implode("\n\n", [
            'data: {"type":"content-delta","delta":{"message":{"content":{"text":"Hi"}}}}',
            'data: {"type":"message-end","delta":{"finish_reason":"COMPLETE","usage":{"billed_units":{"input_tokens":6,"output_tokens":2}}}}',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['cohere' => ['api_key' => 'k', 'default_model' => 'command-r']]]);
        $llm = $this->llmFor('cohere', new CohereProvider($config->provider('cohere')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);
        $response = $this->finalResponse($chunks);

        $this->assertSame(6, $response->usage->promptTokens);
        $this->assertSame(2, $response->usage->completionTokens);
        $this->assertSame(8, $response->usage->totalTokens);
        // No price table entry for 'command-r' → cost is null, never guessed.
        $this->assertNull($response->cost);
    }

    public function test_openai_compatible_stream_without_usage_marks_usage_not_reported(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertSame('Hi', $response->content);
        $this->assertFalse($response->usage->reported);
        $this->assertFalse($response->usage->breakdownReported);
        $this->assertNull($response->cost);
    }

    public function test_openai_compatible_stream_with_usage_marks_usage_reported(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":10,"completion_tokens":5,"total_tokens":15}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertTrue($response->usage->reported);
        $this->assertTrue($response->usage->breakdownReported);
    }

    /** S5/L4 — breakdownReported combines across usage-bearing chunks with AND, never losing a false. */
    public function test_breakdown_reported_combines_across_chunks_with_and(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}],"usage":{"prompt_tokens":10,"completion_tokens":5,"total_tokens":15}}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"total_tokens":20}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertTrue($response->usage->reported);
        $this->assertFalse($response->usage->breakdownReported);
    }

    /** Order must not matter: a total-only chunk first and a full breakdown later is still "not fully reported". */
    public function test_breakdown_reported_combines_across_chunks_regardless_of_order(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}],"usage":{"total_tokens":15}}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":10,"completion_tokens":5,"total_tokens":15}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertFalse($response->usage->breakdownReported);
        $this->assertSame(15, $response->usage->totalTokens);
    }

    public function test_openai_compatible_stream_with_only_total_tokens_marks_breakdown_not_reported(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"total_tokens":15}}',
            'data: [DONE]',
        ]) . "\n\n";

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'k', 'default_model' => 'gpt-4o']]]);
        $llm = $this->llmFor('openai', new OpenAIProvider($config->provider('openai')), [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $response = $this->finalResponse($this->collect($llm));

        $this->assertTrue($response->usage->reported);
        $this->assertFalse($response->usage->breakdownReported);
        // The provider's own total survives streaming, as in the non-streamed path (it used to become 0).
        $this->assertSame(15, $response->usage->totalTokens);
        $this->assertNull($response->cost);
    }
}
