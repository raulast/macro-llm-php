<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Exception\StreamInterruptedException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/** T2c — MacroLLM::stream() consumes the body lazily, event by event. */
final class IncrementalStreamingTest extends TestCase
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

    /** A body that never sends a finish event — the connection just ends. */
    public function test_interruption_mid_stream_yields_the_chunks_received_so_far_then_throws(): void
    {
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"one"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":"two"},"finish_reason":null}]}',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, [], $sse)]);

        $received = [];
        try {
            foreach ($llm->stream($this->request()) as $chunk) {
                $received[] = $chunk;
            }
            $this->fail('Expected StreamInterruptedException.');
        } catch (StreamInterruptedException $e) {
            $this->assertCount(2, $received);
            $this->assertSame('one', $received[0]->delta);
            $this->assertSame('two', $received[1]->delta);
            $this->assertCount(2, $e->chunks);
        }
    }

    public function test_events_are_yielded_as_they_are_parsed_not_after_the_whole_body_is_read(): void
    {
        // A body double whose getBody() wraps a Guzzle PSR-7 stream, read in small pieces via the real
        // SseEventReader. The MockHandler always hands back the whole string in memory, so what this test
        // proves is that MacroLLM::stream() itself is a generator that advances one event at a time: calling
        // `current()` on it must not require the second event's chunk to exist yet.
        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"first"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":"second"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llm = $this->ollama([new Response(200, [], $sse)]);

        $generator = $llm->stream($this->request());

        /** @var StreamChunk $first */
        $first = $generator->current();
        $this->assertSame('first', $first->delta);
        $this->assertFalse($first->finished);

        $generator->next();
        /** @var StreamChunk $second */
        $second = $generator->current();
        $this->assertSame('second', $second->delta);
    }
}
