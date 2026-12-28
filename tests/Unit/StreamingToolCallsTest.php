<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\MacroLLM;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/** S2/T2a — streamed tool calls are assembled into the final response. */
final class StreamingToolCallsTest extends TestCase
{
    /** @param list<Response> $queue */
    private function ollama(array $queue): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'qwen3:0.6b', 'base_url' => 'http://ollama.test/v1']],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    /** @param list<Response> $queue */
    private function anthropic(array $queue): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        $config = Config::fromArray([
            'default_provider' => 'anthropic',
            'providers' => ['anthropic' => ['api_key' => 'sk-x', 'default_model' => 'claude-3-5-sonnet-latest', 'base_url' => 'http://anthropic.test']],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new AnthropicProvider($config->provider('anthropic')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    /** @param list<Response> $queue */
    private function gemini(array $queue): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        $config = Config::fromArray([
            'default_provider' => 'gemini',
            'providers' => ['gemini' => ['api_key' => 'k', 'default_model' => 'gemini-2.0-flash', 'base_url' => 'http://gemini.test']],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new GeminiProvider($config->provider('gemini')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    private function request(): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')]);
    }

    /** @return StreamChunk[] */
    private function collect(MacroLLM $llm): array
    {
        return iterator_to_array($llm->stream($this->request()), false);
    }

    public function test_openai_compatible_fragmented_arguments_across_two_interleaved_tool_calls(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_a","function":{"name":"get_weather","arguments":""}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":1,"id":"call_b","function":{"name":"get_time","arguments":""}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"function":{"arguments":"{\\"cit"}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":1,"function":{"arguments":"{\\"tz\\":"}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"function":{"arguments":"y\\":\\"Bogota\\"}"}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":1,"function":{"arguments":"\\"UTC\\"}"}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);

        $deltaChunks = array_values(array_filter($chunks, fn (StreamChunk $c) => $c->toolCallDeltas !== []));
        $this->assertCount(6, $deltaChunks);
        $this->assertSame('get_weather', $deltaChunks[0]->toolCallDeltas[0]->name);
        $this->assertSame('call_a', $deltaChunks[0]->toolCallDeltas[0]->id);

        $final = end($chunks);
        $this->assertTrue($final->finished);
        $this->assertSame(FinishReason::ToolCalls, $final->response->finishReason);
        $toolCalls = $final->response->toolCalls;
        $this->assertCount(2, $toolCalls);
        $this->assertSame('call_a', $toolCalls[0]->id);
        $this->assertSame('get_weather', $toolCalls[0]->name);
        $this->assertSame(['city' => 'Bogota'], $toolCalls[0]->arguments);
        $this->assertSame('call_b', $toolCalls[1]->id);
        $this->assertSame('get_time', $toolCalls[1]->name);
        $this->assertSame(['tz' => 'UTC'], $toolCalls[1]->arguments);
    }

    public function test_ollama_single_chunk_whole_tool_call(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Bogota\\"}"}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);

        $final = end($chunks);
        $this->assertSame(FinishReason::ToolCalls, $final->response->finishReason);
        $this->assertCount(1, $final->response->toolCalls);
        $this->assertSame(['city' => 'Bogota'], $final->response->toolCalls[0]->arguments);
    }

    public function test_two_parallel_tool_calls_in_one_event_are_both_kept(): void
    {
        // Ollama sends parallel tool calls whole, in a single event. Every fragment must reach the response.
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":['
                . '{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Bogota\\"}"}},'
                . '{"index":1,"id":"call_2","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Lima\\"}"}}'
                . ']}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $final = $this->finalOf($this->collect($this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)])));

        $this->assertCount(2, $final->response->toolCalls);
        $this->assertSame(['call_1', 'call_2'], array_map(fn ($c) => $c->id, $final->response->toolCalls));
        $this->assertSame(['city' => 'Lima'], $final->response->toolCalls[1]->arguments);
    }

    public function test_arguments_already_decoded_as_an_object_are_accepted(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":{"city":"Bogota"}}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $final = $this->finalOf($this->collect($this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)])));

        $this->assertSame(['city' => 'Bogota'], $final->response->toolCalls[0]->arguments);
    }

    public function test_text_in_the_same_event_as_a_tool_fragment_is_not_dropped(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Checking. ","tool_calls":[{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":"{}"}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $chunks = $this->collect($this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]));

        $this->assertSame('Checking. ', implode('', array_map(fn (StreamChunk $c) => $c->delta, $chunks)));
        $this->assertCount(1, $this->finalOf($chunks)->response->toolCalls);
    }

    /** @param StreamChunk[] $chunks */
    private function finalOf(array $chunks): StreamChunk
    {
        return end($chunks);
    }

    public function test_anthropic_input_json_delta_pieces(): void
    {
        $sse = implode("\n\n", [
            'event: content_block_start',
            'data: {"type":"content_block_start","index":0,"content_block":{"type":"tool_use","id":"toolu_1","name":"get_weather"}}',
            'event: content_block_delta',
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":"{\\"city\\":"}}',
            'event: content_block_delta',
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":"\\"Bogota\\"}"}}',
            'event: content_block_stop',
            'data: {"type":"content_block_stop","index":0}',
            'event: message_delta',
            'data: {"type":"message_delta","delta":{"stop_reason":"tool_use"}}',
            'event: message_stop',
            'data: {"type":"message_stop"}',
        ]) . "\n\n";

        $llm = $this->anthropic([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);

        $deltaChunks = array_values(array_filter($chunks, fn (StreamChunk $c) => $c->toolCallDeltas !== []));
        $this->assertCount(3, $deltaChunks);
        $this->assertSame('toolu_1', $deltaChunks[0]->toolCallDeltas[0]->id);
        $this->assertSame('get_weather', $deltaChunks[0]->toolCallDeltas[0]->name);

        $final = end($chunks);
        $this->assertSame(FinishReason::ToolCalls, $final->response->finishReason);
        $this->assertCount(1, $final->response->toolCalls);
        $this->assertSame('toolu_1', $final->response->toolCalls[0]->id);
        $this->assertSame('get_weather', $final->response->toolCalls[0]->name);
        $this->assertSame(['city' => 'Bogota'], $final->response->toolCalls[0]->arguments);
    }

    public function test_gemini_function_call_part_arrives_complete(): void
    {
        $sse = 'data: {"candidates":[{"content":{"parts":[{"functionCall":{"name":"get_weather","args":{"city":"Bogota"}}}]},"finishReason":"STOP"}]}'
            . "\n\n";

        $llm = $this->gemini([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);

        $final = end($chunks);
        $this->assertSame(FinishReason::ToolCalls, $final->response->finishReason);
        $this->assertCount(1, $final->response->toolCalls);
        $this->assertSame('get_weather', $final->response->toolCalls[0]->name);
        $this->assertSame(['city' => 'Bogota'], $final->response->toolCalls[0]->arguments);
    }

    public function test_plain_text_streaming_is_unaffected(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Hello"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":" world"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);
        $chunks = $this->collect($llm);

        $final = end($chunks);
        $this->assertSame(FinishReason::Stop, $final->response->finishReason);
        $this->assertSame([], $final->response->toolCalls);
        $this->assertSame('Hello world', $final->response->content);
    }

    public function test_two_sequential_streams_on_the_same_provider_instance_do_not_share_tool_state(): void
    {
        $sseWithTool = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_x","function":{"name":"f","arguments":"{}"}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";
        $sseTextOnly = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"hi"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sseWithTool),
            new Response(200, ['Content-Type' => 'text/event-stream'], $sseTextOnly),
        ]);

        $first = $this->finalOf($this->collect($llm));
        $this->assertSame(FinishReason::ToolCalls, $first->response->finishReason);

        $second = $this->finalOf($this->collect($llm));
        $this->assertSame(FinishReason::Stop, $second->response->finishReason);
        $this->assertSame([], $second->response->toolCalls);
    }

    /**
     * A server tool (web search) runs on Anthropic's side. If its query streams as input_json_delta, those fragments
     * belong to a block that never started as a client tool_use: they must not become a nameless client tool call,
     * which the Agent would try to execute and the next request would fail with a dangling tool result.
     */
    public function test_fragments_of_a_server_tool_block_never_become_a_client_tool_call(): void
    {
        $sse = implode("\n\n", [
            'event: content_block_start',
            'data: {"type":"content_block_start","index":0,"content_block":{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{}}}',
            'event: content_block_delta',
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":"{\\"query\\":\\"weather\\"}"}}',
            'event: content_block_stop',
            'data: {"type":"content_block_stop","index":0}',
            'event: content_block_start',
            'data: {"type":"content_block_start","index":1,"content_block":{"type":"text","text":""}}',
            'event: content_block_delta',
            'data: {"type":"content_block_delta","index":1,"delta":{"type":"text_delta","text":"Sunny."}}',
            'event: message_delta',
            'data: {"type":"message_delta","delta":{"stop_reason":"end_turn"}}',
            'event: message_stop',
            'data: {"type":"message_stop"}',
        ]) . "\n\n";

        $chunks = $this->collect($this->anthropic([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]));
        $final = end($chunks);

        $this->assertSame([], $final->response->toolCalls);
        $this->assertNotSame(FinishReason::ToolCalls, $final->response->finishReason);
        $this->assertSame('Sunny.', $final->response->content);
    }
}
