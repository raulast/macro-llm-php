<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\Agent;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Exception\ExtraBodyConflictException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

final class GenerationOptionsIntegrationTest extends TestCase
{
    private const REPLY = '{"choices":[{"message":{"role":"assistant","content":"hi"},"finish_reason":"stop"}]}';

    /**
     * @param  array<string, mixed>  $providerExtra
     * @param  list<Response>       $queue
     * @param  array<int, mixed>    $history
     */
    private function makeLLM(array $providerExtra, array $queue, array &$history = []): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-test', 'default_model' => 'gpt-4o'] + $providerExtra,
            ],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);
    }

    /** @param array<int, mixed> $history */
    private function sentBody(array $history, int $i = 0): array
    {
        return json_decode((string) $history[$i]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_stream_carries_options_in_the_rebuilt_request(): void
    {
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"hi\"},\"finish_reason\":null}]}\n\n"
            . "data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n";
        $history = [];
        $llm = $this->makeLLM([], [new Response(200, ['Content-Type' => 'text/event-stream'], $sse)], $history);

        $options = new GenerationOptions(temperature: 0.2, maxTokens: 10, seed: 1);
        $request = new InternalRequest(messages: [InternalMessage::user('hi')], options: $options);

        iterator_to_array($llm->stream($request), false);
        $body = $this->sentBody($history);

        $this->assertSame(0.2, $body['temperature']);
        $this->assertSame(10, $body['max_tokens']);
        $this->assertSame(1, $body['seed']);
    }

    public function test_agent_passes_options_from_config_into_the_request(): void
    {
        $history = [];
        $llm = $this->makeLLM([], [new Response(200, [], self::REPLY)], $history);

        $config = new AgentConfig(provider: 'openai', options: new GenerationOptions(temperature: 0.1, maxTokens: 5));
        $agent = new Agent($llm, $config);
        $agent->run('hi');

        $body = $this->sentBody($history);
        $this->assertSame(0.1, $body['temperature']);
        $this->assertSame(5, $body['max_tokens']);
    }

    public function test_agent_request_options_win_over_config_options(): void
    {
        $history = [];
        $llm = $this->makeLLM([], [new Response(200, [], self::REPLY)], $history);

        $config = new AgentConfig(provider: 'openai', options: new GenerationOptions(temperature: 0.1));
        $agent = new Agent($llm, $config);
        $agent->run(new InternalRequest(
            messages: [InternalMessage::user('hi')],
            options: new GenerationOptions(temperature: 0.9),
        ));

        $body = $this->sentBody($history);
        $this->assertSame(0.9, $body['temperature']);
    }

    public function test_extra_body_naming_a_field_options_also_builds_is_a_conflict(): void
    {
        $history = [];
        $llm = $this->makeLLM(['extra_body' => ['temperature' => 0.3]], [new Response(200, [], self::REPLY)], $history);

        $request = new InternalRequest(
            messages: [InternalMessage::user('hi')],
            options: new GenerationOptions(temperature: 0.5),
        );

        try {
            $llm->chat($request);
            $this->fail('expected ExtraBodyConflictException');
        } catch (ExtraBodyConflictException $e) {
            $this->assertSame('openai', $e->providerName);
            $this->assertSame('temperature', $e->field);
        }

        $this->assertCount(0, $history);
    }
}
