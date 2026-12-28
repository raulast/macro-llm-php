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
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\ObservationType;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

final class MacroLLMCostTest extends TestCase
{
    private function openAiReply(int $promptTokens, int $completionTokens): string
    {
        return json_encode([
            'id' => 'chatcmpl-1',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => 'hi'],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $promptTokens + $completionTokens,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function makeLLM(array $queue, array $configOverrides = []): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        $config = Config::fromArray(array_replace_recursive([
            'default_provider' => 'openai',
            'providers' => [
                'openai' => [
                    'api_key' => 'test-key',
                    'default_model' => 'gpt-4o',
                    'base_url' => 'http://fake-openai.test',
                ],
            ],
        ], $configOverrides));

        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));

        return new MacroLLM(
            $config,
            $providers,
            new ToolRegistry(),
            new SkillRegistry(new ToolRegistry()),
            httpHandlerFactory: fn () => $stack,
        );
    }

    private function request(): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')]);
    }

    public function test_chat_response_carries_cost_computed_from_usage(): void
    {
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply(2000, 1000))]);

        $response = $llm->chat($this->request());

        // gpt-4o: 2.50/10 per 1M -> 2000*2.5/1e6=0.005, 1000*10/1e6=0.01, total 0.015
        $this->assertNotNull($response->cost);
        $this->assertSame(0.015, $response->cost->total);
        // No cached tokens reported: OpenAI's cached-input discount cannot apply, so with nothing in
        // doubt this is exact, not an upper bound (T2).
        $this->assertFalse($response->cost->isUpperBound);
    }

    public function test_config_pricing_override_wins_for_chat_cost(): void
    {
        $llm = $this->makeLLM(
            [new Response(200, [], $this->openAiReply(1_000_000, 1_000_000))],
            ['pricing' => ['openai' => ['gpt-4o' => ['input' => 1.0, 'output' => 1.0]]]],
        );

        $response = $llm->chat($this->request());

        $this->assertSame(1.0, $response->cost->inputCost);
        $this->assertSame(1.0, $response->cost->outputCost);
    }

    public function test_response_with_no_usage_reported_has_null_cost_not_guessed_zero(): void
    {
        $llm = $this->makeLLM([new Response(200, [], $this->openAiReply(0, 0))]);

        $response = $llm->chat($this->request());

        $this->assertNull($response->cost);
    }

    public function test_response_observation_carries_the_cost_in_context(): void
    {
        $observed = [];
        $observer = new CallbackObserver(function ($observation) use (&$observed): void {
            $observed[] = $observation;
        });

        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $this->openAiReply(2000, 1000))]));
        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => ['openai' => [
                'api_key' => 'test-key', 'default_model' => 'gpt-4o', 'base_url' => 'http://fake-openai.test',
            ]],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));
        $llm = new MacroLLM($config, $providers, new ToolRegistry(), new SkillRegistry(new ToolRegistry()),
            httpHandlerFactory: fn () => $stack, observer: $observer);

        $llm->chat($this->request());

        $responseObservation = null;
        foreach ($observed as $observation) {
            if ($observation->type === ObservationType::Response) {
                $responseObservation = $observation;
            }
        }

        $this->assertNotNull($responseObservation);
        $this->assertArrayHasKey('cost', $responseObservation->context);
        $this->assertSame(0.015, $responseObservation->context['cost']->total);
    }
}
