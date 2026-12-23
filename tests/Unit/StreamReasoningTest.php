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
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/** T7a — MacroLLM::stream() assembles the final response's `reasoning` from reasoningDelta chunks. */
final class StreamReasoningTest extends TestCase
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

    private function request(): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')]);
    }

    public function test_reasoning_deltas_are_assembled_into_the_final_response(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"reasoning":"Let me "},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"reasoning":"think."},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":"4"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, [], $sse)]);
        /** @var StreamChunk[] $chunks */
        $chunks = iterator_to_array($llm->stream($this->request()), false);
        $response = end($chunks)->response;

        $this->assertSame('Let me think.', $response->reasoning);
        $this->assertSame('4', $response->content);
    }

    public function test_no_reasoning_deltas_leaves_reasoning_null(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"4"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, [], $sse)]);
        $chunks = iterator_to_array($llm->stream($this->request()), false);
        $response = end($chunks)->response;

        $this->assertNull($response->reasoning);
    }
}
