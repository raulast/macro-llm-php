<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A provider's own `timeout` wins over the global one in chat() and stream(). Reported by contextchatbot: with
 * `timeout: 240` on the Ollama provider, every call to a slow CPU model was still cut at the global 30 s
 * (cURL 28 "Operation timed out after 30002 ms").
 */
final class ProviderTimeoutTest extends TestCase
{
    private const CHAT = '{"choices":[{"message":{"role":"assistant","content":"ok"},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}';
    private const STREAM = "data: {\"choices\":[{\"delta\":{\"content\":\"ok\"},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n";

    /** @param array<int, array<string, mixed>> $history */
    private function llm(?int $providerTimeout, Response $response, array &$history): MacroLLM
    {
        $provider = ['default_model' => 'qwen3:0.6b', 'base_url' => 'http://ollama.test/v1'];
        if ($providerTimeout !== null) {
            $provider['timeout'] = $providerTimeout;
        }
        $config = Config::fromArray(['default_provider' => 'ollama', 'timeout' => 30, 'retries' => 0, 'providers' => ['ollama' => $provider]]);
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($history));
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    public function test_chat_uses_the_provider_timeout_over_the_global_one(): void
    {
        $history = [];
        $this->llm(240, new Response(200, [], self::CHAT), $history)
            ->chat(new InternalRequest([InternalMessage::user('hi')]));

        $this->assertSame(240, $history[0]['options']['timeout']);
    }

    public function test_stream_uses_the_provider_timeout_over_the_global_one(): void
    {
        $history = [];
        $llm = $this->llm(240, new Response(200, ['Content-Type' => 'text/event-stream'], self::STREAM), $history);
        foreach ($llm->stream(new InternalRequest([InternalMessage::user('hi')], stream: true)) as $chunk) {
        }

        $this->assertSame(240, $history[0]['options']['timeout']);
    }

    public function test_a_provider_without_its_own_timeout_keeps_the_global_one(): void
    {
        $history = [];
        $this->llm(null, new Response(200, [], self::CHAT), $history)
            ->chat(new InternalRequest([InternalMessage::user('hi')]));

        $this->assertSame(30, $history[0]['options']['timeout']);
    }

    /** The per-provider `retries` override is honoured too: global retries 0, provider retries 1 → two attempts. */
    public function test_chat_uses_the_provider_retries_over_the_global_ones(): void
    {
        $history = [];
        $config = Config::fromArray(['default_provider' => 'ollama', 'retries' => 0, 'providers' => ['ollama' => [
            'default_model' => 'qwen3:0.6b', 'base_url' => 'http://ollama.test/v1', 'retries' => 1, 'retry_delay_ms' => 1,
        ]]]);
        $stack = HandlerStack::create(new MockHandler([new Response(503, [], '{}'), new Response(200, [], self::CHAT)]));
        $stack->push(Middleware::history($history));
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);

        $this->assertSame('ok', $llm->chat(new InternalRequest([InternalMessage::user('hi')]))->content);
        $this->assertCount(2, $history);
    }
}
