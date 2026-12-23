<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Observability;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;
use MacroLLM\MacroLLM;
use MacroLLM\Message\AudioRequest;
use MacroLLM\Message\EmbeddingRequest;
use MacroLLM\Message\ImageRequest;
use MacroLLM\Message\RerankingRequest;
use MacroLLM\Message\TranscriptionRequest;
use MacroLLM\Message\TranslationRequest;
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Observability\ObservationType;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

final class CapabilityObservationTest extends TestCase
{
    /** @return list<Observation> */
    private function recorder(): array
    {
        return [];
    }

    private function llmWithObserver(ProviderRegistry $providers, Config $config, array &$seen): MacroLLM
    {
        $tools = new ToolRegistry();
        $observer = new CallbackObserver(function (Observation $o) use (&$seen): void {
            $seen[] = $o;
        });

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), observer: $observer);
    }

    public function test_embed_emits_request_then_response_with_capability_and_usage(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'data' => [['embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'mxbai-embed-large', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $llm->embed(new EmbeddingRequest(inputs: ['hello']), provider: 'ollama');

        $this->assertCount(2, $seen);
        [$request, $response] = $seen;
        $this->assertSame(ObservationType::Request, $request->type);
        $this->assertSame(ObservationType::Response, $response->type);
        $this->assertSame($request->requestId, $response->requestId);
        $this->assertSame('embed', $request->context['capability']);
        $this->assertSame('embed', $response->context['capability']);
        $this->assertSame('ollama', $request->provider);
        $this->assertNotNull($response->usage);
        $this->assertSame(3, $response->usage->promptTokens);
    }

    public function test_image_emits_request_then_response(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'data' => [['b64_json' => base64_encode('PNGDATA')]],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-test', 'default_model' => 'dall-e-3']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $llm->image(new ImageRequest(prompt: 'a cat'), provider: 'openai');

        $this->assertCount(2, $seen);
        $this->assertSame(ObservationType::Request, $seen[0]->type);
        $this->assertSame(ObservationType::Response, $seen[1]->type);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
        $this->assertSame('image', $seen[0]->context['capability']);
    }

    public function test_audio_emits_request_then_response(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'WAVBYTES')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'phonon:40m-es', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $llm->audio(new AudioRequest(text: 'Hola'), provider: 'ollama');

        $this->assertCount(2, $seen);
        $this->assertSame('audio', $seen[0]->context['capability']);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
    }

    public function test_transcribe_emits_request_then_response(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"text":"hola"}')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $path = tempnam(sys_get_temp_dir(), 'macro-llm-obs-');
        file_put_contents($path, 'AUDIO');

        try {
            $llm->transcribe(new TranscriptionRequest($path, model: 'lfm3-omni:latest'), provider: 'ollama');
        } finally {
            unlink($path);
        }

        $this->assertCount(2, $seen);
        $this->assertSame('transcribe', $seen[0]->context['capability']);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
    }

    public function test_translate_emits_request_then_response(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"text":"Bonjour"}')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $path = tempnam(sys_get_temp_dir(), 'macro-llm-obs-translate-');
        file_put_contents($path, 'AUDIO');

        try {
            $llm->translate(new TranslationRequest($path, toLanguage: 'fr'), provider: 'ollama');
        } finally {
            unlink($path);
        }

        $this->assertCount(2, $seen);
        $this->assertSame('translate', $seen[0]->context['capability']);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
    }

    public function test_rerank_emits_request_then_response(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'results' => [['index' => 0, 'relevance_score' => 0.9]],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'cohere',
            'providers' => ['cohere' => ['api_key' => 'test-key', 'default_model' => 'rerank-v3.5']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new CohereProvider($config->provider('cohere'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $llm->rerank(new RerankingRequest(query: 'q', documents: ['a', 'b']), provider: 'cohere');

        $this->assertCount(2, $seen);
        $this->assertSame('rerank', $seen[0]->context['capability']);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
    }

    public function test_decide_emits_request_then_response_with_input_tokens_as_usage(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'model' => 'laya',
            'answers' => ['fraud' => ['type' => 'noul', 'noul' => 0.1]],
            'usage' => ['input_tokens' => 7],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'laya', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        $llm->decide(new DecisionRequest(state: [], questions: ['fraud' => Question::noul('Fraud?')]));

        $this->assertCount(2, $seen);
        $this->assertSame('decide', $seen[0]->context['capability']);
        $this->assertSame($seen[0]->requestId, $seen[1]->requestId);
        $this->assertNotNull($seen[1]->usage);
        $this->assertSame(7, $seen[1]->usage->promptTokens);
    }

    public function test_error_from_provider_emits_error_observation_and_exception_is_rethrown_unchanged(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(500, [], 'boom')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'mxbai-embed-large', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        try {
            $llm->embed(new EmbeddingRequest(inputs: ['hello']), provider: 'ollama');
            $this->fail('expected an exception');
        } catch (\Throwable $e) {
            $caught = $e;
        }

        $this->assertCount(2, $seen);
        $this->assertSame(ObservationType::Request, $seen[0]->type);
        $this->assertSame(ObservationType::Error, $seen[1]->type);
        $this->assertSame($caught, $seen[1]->error);
        $this->assertSame('embed', $seen[1]->context['capability']);
    }

    public function test_unsupported_provider_emits_nothing(): void
    {
        $config = Config::fromArray([
            'providers' => ['anthropic' => ['api_key' => 'sk-test', 'default_model' => 'claude-3-5-sonnet-latest']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new AnthropicProvider($config->provider('anthropic')));

        $seen = [];
        $llm = $this->llmWithObserver($providers, $config, $seen);

        try {
            $llm->embed(new EmbeddingRequest(inputs: ['hello']), provider: 'anthropic');
            $this->fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                "Provider 'anthropic' does not support embeddings. Use a provider that implements EmbeddingProviderInterface.",
                $e->getMessage()
            );
        }

        $this->assertSame([], $seen);
    }

    public function test_throwing_observer_does_not_break_the_call(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'data' => [['embedding' => [0.1, 0.2]]],
        ]))]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'mxbai-embed-large', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        $tools = new ToolRegistry();
        $observer = new CallbackObserver(function (): void {
            throw new \RuntimeException('observer exploded');
        });
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), observer: $observer);

        $response = $llm->embed(new EmbeddingRequest(inputs: ['hello']), provider: 'ollama');

        $this->assertCount(2, $response->embeddings[0]);
    }
}
