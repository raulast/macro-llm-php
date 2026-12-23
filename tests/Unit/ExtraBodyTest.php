<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\ExtraBodyConflictException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/**
 * Provider-level body fields: `extra_body` (any field the package does not model) and `reasoning_effort`
 * (the field that switches reasoning off on Ollama's `/v1`, where `think: false` is ignored).
 *
 * Field evidence, lfm3:1.7b on Ollama 0.40.19: no field 10.5 s with reasoning; `"think": false` 8.6 s still
 * reasoning; `"reasoning_effort": "none"` 0.87 s, no reasoning.
 *
 * The fields live on the provider, not on the request, because a request can hop to a fallback provider of another
 * family that would reject them.
 */
final class ExtraBodyTest extends TestCase
{
    private const OPENAI_REPLY = '{"choices":[{"message":{"role":"assistant","content":"hi"},"finish_reason":"stop"}]}';

    private const ANTHROPIC_REPLY = '{"id":"msg_1","type":"message","role":"assistant",'
        . '"content":[{"type":"text","text":"from the secondary"}],"stop_reason":"end_turn",'
        . '"usage":{"input_tokens":1,"output_tokens":2}}';

    /**
     * @param  array<string, mixed>     $ollama   extra keys for the ollama provider config
     * @param  list<Response>           $queue
     * @param  array<int, mixed>        $history
     */
    private function makeLLM(array $ollama, array $queue, array &$history = []): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => [
                'ollama' => ['default_model' => 'lfm3:1.7b', 'base_url' => 'http://ollama.test/v1'] + $ollama,
                'anthropic' => [
                    'api_key' => 'sk-secondary',
                    'default_model' => 'claude-3-5-sonnet-latest',
                    'base_url' => 'http://secondary.test',
                ],
            ],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama')));
        $providers->register(new AnthropicProvider($config->provider('anthropic')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    private function request(?Config $override = null): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')], configOverride: $override);
    }

    /** @param array<int, mixed> $history */
    private function sentBody(array $history, int $i = 0): array
    {
        return json_decode((string) $history[$i]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_without_extra_fields_the_payload_is_unchanged(): void
    {
        $history = [];
        $this->makeLLM([], [new Response(200, [], self::OPENAI_REPLY)], $history)->chat($this->request());

        $this->assertSame(['model', 'messages'], array_keys($this->sentBody($history)));
    }

    public function test_reasoning_effort_reaches_the_body(): void
    {
        $history = [];
        $llm = $this->makeLLM(['reasoning_effort' => 'none'], [new Response(200, [], self::OPENAI_REPLY)], $history);

        $this->assertSame('hi', $llm->chat($this->request())->content);
        $this->assertSame('none', $this->sentBody($history)['reasoning_effort']);
    }

    public function test_extra_body_is_merged_into_the_body_with_nested_values_intact(): void
    {
        $history = [];
        $llm = $this->makeLLM(
            ['extra_body' => ['temperature' => 0.2, 'options' => ['num_ctx' => 8192], 'stop' => []]],
            [new Response(200, [], self::OPENAI_REPLY)],
            $history,
        );

        $llm->chat($this->request());
        $body = $this->sentBody($history);

        $this->assertSame(0.2, $body['temperature']);
        $this->assertSame(['num_ctx' => 8192], $body['options']);
        $this->assertSame([], $body['stop']);
        $this->assertSame('lfm3:1.7b', $body['model']);
    }

    public function test_the_streaming_path_carries_the_same_fields(): void
    {
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"hi\"},\"finish_reason\":null}]}\n\n"
            . "data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n";
        $history = [];
        $llm = $this->makeLLM(
            ['reasoning_effort' => 'none', 'extra_body' => ['temperature' => 0]],
            [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)],
            $history,
        );

        iterator_to_array($llm->stream($this->request()), false);
        $body = $this->sentBody($history);

        $this->assertTrue($body['stream']);
        $this->assertSame('none', $body['reasoning_effort']);
        $this->assertSame(0, $body['temperature']);
    }

    public function test_a_per_request_override_replaces_the_provider_fields(): void
    {
        $history = [];
        $llm = $this->makeLLM(['reasoning_effort' => 'none'], [new Response(200, [], self::OPENAI_REPLY)], $history);

        $override = new Config(providers: ['ollama' => new ProviderConfig(
            apiKey: null,
            defaultModel: 'lfm3:1.7b',
            reasoningEffort: 'high',
            extraBody: ['seed' => 7],
        )]);
        $llm->chat($this->request($override));
        $body = $this->sentBody($history);

        $this->assertSame('high', $body['reasoning_effort']);
        $this->assertSame(7, $body['seed']);
    }

    public function test_a_fallback_provider_does_not_receive_the_primary_fields(): void
    {
        $history = [];
        $llm = $this->makeLLM(
            ['reasoning_effort' => 'none', 'extra_body' => ['seed' => 7], 'fallback' => ['anthropic']],
            [new Response(503, [], 'down'), new Response(200, [], self::ANTHROPIC_REPLY)],
            $history,
        );

        $this->assertSame('from the secondary', $llm->chat($this->request())->content);
        $this->assertCount(2, $history);
        $second = $this->sentBody($history, 1);
        $this->assertArrayNotHasKey('reasoning_effort', $second);
        $this->assertArrayNotHasKey('seed', $second);
    }

    public function test_extra_body_cannot_replace_a_field_the_package_builds_and_nothing_is_sent(): void
    {
        $history = [];
        $llm = $this->makeLLM(
            ['extra_body' => ['model' => 'other'], 'fallback' => ['anthropic']],
            [new Response(200, [], self::OPENAI_REPLY), new Response(200, [], self::ANTHROPIC_REPLY)],
            $history,
        );

        try {
            $llm->chat($this->request());
            $this->fail('expected ExtraBodyConflictException');
        } catch (ExtraBodyConflictException $e) {
            $this->assertSame('ollama', $e->providerName);
            $this->assertSame('model', $e->field);
            $this->assertSame(
                'Provider "ollama": extra_body field "model" collides with a field the package builds. '
                . 'Remove it from extra_body or use the dedicated option.',
                $e->getMessage(),
            );
        }

        // A configuration error never spends a request, and never hops to the fallback.
        $this->assertCount(0, $history);
    }

    /** S5/T5b — the package now builds `stream_options` on every streamed OpenAI-compatible request; naming it
     *  in extra_body must still conflict, same as any other field the package builds. */
    public function test_extra_body_naming_stream_options_still_conflicts_on_a_stream(): void
    {
        $history = [];
        $llm = $this->makeLLM(
            ['extra_body' => ['stream_options' => ['include_usage' => false]]],
            [],
            $history,
        );

        try {
            iterator_to_array($llm->stream($this->request()));
            $this->fail('expected ExtraBodyConflictException');
        } catch (ExtraBodyConflictException $e) {
            $this->assertSame('ollama', $e->providerName);
            $this->assertSame('stream_options', $e->field);
        }

        $this->assertCount(0, $history);
    }

    public function test_reasoning_effort_twice_is_a_conflict(): void
    {
        $history = [];
        $llm = $this->makeLLM(
            ['reasoning_effort' => 'none', 'extra_body' => ['reasoning_effort' => 'low']],
            [new Response(200, [], self::OPENAI_REPLY)],
            $history,
        );

        $this->expectException(ExtraBodyConflictException::class);
        try {
            $llm->chat($this->request());
        } finally {
            $this->assertCount(0, $history);
        }
    }

    public function test_config_exposes_the_fields_by_key(): void
    {
        $config = Config::fromArray(['providers' => ['ollama' => [
            'default_model' => 'lfm3:1.7b',
            'reasoning_effort' => 'none',
            'extra_body' => ['seed' => 7],
        ]]]);

        $this->assertSame('none', $config->get('providers.ollama.reasoning_effort'));
        $this->assertSame(['seed' => 7], $config->get('providers.ollama.extra_body'));
        $this->assertNull(Config::fromArray(['providers' => ['ollama' => ['default_model' => 'x']]])
            ->get('providers.ollama.reasoning_effort'));
    }
}
