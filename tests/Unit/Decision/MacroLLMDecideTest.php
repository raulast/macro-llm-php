<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Decision;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;
use MacroLLM\MacroLLM;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

final class MacroLLMDecideTest extends TestCase
{
    public function test_decide_routes_to_a_provider_implementing_the_decision_interface(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'model' => 'laya',
            'answers' => ['fraud' => ['type' => 'noul', 'noul' => 0.1]],
            'usage' => ['input_tokens' => 1],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'laya', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $response = $llm->decide(new DecisionRequest(state: [], questions: ['fraud' => Question::noul('Fraud?')]));

        $this->assertSame(0.1, $response->answer('fraud')->noul);
        $this->assertCount(1, $history);
    }

    public function test_a_provider_without_decision_support_is_rejected_and_nothing_is_sent(): void
    {
        $config = Config::fromArray([
            'providers' => ['anthropic' => ['api_key' => 'sk-test', 'default_model' => 'claude-3-5-sonnet-latest']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new AnthropicProvider($config->provider('anthropic')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Provider 'anthropic' does not support decisions. Use a provider that implements DecisionProviderInterface.");
        $llm->decide(new DecisionRequest(state: [], questions: ['fraud' => Question::noul('Fraud?')]), provider: 'anthropic');
    }

    public function test_an_invalid_request_never_reaches_the_http_layer(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'laya', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        try {
            $llm->decide(new DecisionRequest(state: [], questions: []));
            $this->fail('expected DecisionValidationException');
        } catch (\MacroLLM\Exception\DecisionValidationException) {
            // expected
        }

        $this->assertCount(0, $history);
    }
}
