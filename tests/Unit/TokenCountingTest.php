<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Context\TokenCount;
use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\WebSearch;
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

/**
 * T6/S6: exact (or provider-estimated) token counting. Wire shapes per odd/tasks/model-capabilities.md L5.
 *
 * @phpstan-type History array<int, array{request: \Psr\Http\Message\RequestInterface}>
 */
final class TokenCountingTest extends TestCase
{
    /**
     * @param  list<Response>  $queue
     * @param  History  $history
     */
    private function anthropic(array $queue, array &$history = []): AnthropicProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new AnthropicProvider(
            new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-5-6'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    /** @param list<Response> $queue */
    private function gemini(array $queue, array &$history = []): GeminiProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new GeminiProvider(
            new ProviderConfig(apiKey: 'g-test', defaultModel: 'gemini-2.0-flash'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    /** @param list<Response> $queue */
    private function openai(array $queue, array &$history = []): OpenAIProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new OpenAIProvider(
            new ProviderConfig(apiKey: 'sk-test', defaultModel: 'gpt-4o'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    /** @param list<Response> $queue */
    private function ollama(array $queue, array &$history = []): OllamaProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new OllamaProvider(
            new ProviderConfig(apiKey: null, defaultModel: 'qwen3:0.6b'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    private function rawBody(array $history, int $index = 0): array
    {
        return json_decode((string) $history[$index]['request']->getBody(), true);
    }

    // ── Anthropic ────────────────────────────────────────────────────────

    public function testAnthropicCountTokensSendsExactBodyAndParsesEstimateSource(): void
    {
        $history = [];
        $provider = $this->anthropic([
            new Response(200, [], json_encode(['input_tokens' => 14])),
        ], $history);

        $request = new InternalRequest([
            InternalMessage::system('Be terse.'),
            InternalMessage::user('Hola'),
        ]);

        $result = $provider->countTokens($request);

        $this->assertInstanceOf(TokenCount::class, $result);
        $this->assertSame(14, $result->inputTokens);
        $this->assertSame('provider-estimate', $result->source);
        $this->assertSame('anthropic', $result->provider);

        $body = $this->rawBody($history);
        $this->assertSame('/v1/messages/count_tokens', $history[0]['request']->getUri()->getPath());
        $this->assertSame('claude-sonnet-5-6', $body['model']);
        $this->assertSame('Be terse.', $body['system']);
        $this->assertSame('Hola', $body['messages'][0]['content']);
        $this->assertArrayNotHasKey('max_tokens', $body);
    }

    public function testAnthropicRejectsUrlDocumentSourceWithoutAnyRequest(): void
    {
        $history = [];
        $provider = $this->anthropic([], $history);

        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::text('summarize'),
                ContentPart::document(MediaFile::fromUrl('https://example.com/a.pdf')),
            ),
        ]);

        $this->expectException(InvalidGenerationOptionsException::class);

        try {
            $provider->countTokens($request);
        } finally {
            $this->assertCount(0, $history);
        }
    }

    public function testAnthropicRejectsWebSearchWithoutAnyRequest(): void
    {
        $history = [];
        $provider = $this->anthropic([], $history);

        $request = new InternalRequest(
            [InternalMessage::user('search this')],
            options: new \MacroLLM\Message\GenerationOptions(webSearch: new WebSearch()),
        );

        $this->expectException(InvalidGenerationOptionsException::class);

        try {
            $provider->countTokens($request);
        } finally {
            $this->assertCount(0, $history);
        }
    }

    // ── Gemini ───────────────────────────────────────────────────────────

    public function testGeminiCountTokensSendsGenerateContentRequestWrapperAndParsesDetails(): void
    {
        $history = [];
        $provider = $this->gemini([
            new Response(200, [], json_encode([
                'totalTokens' => 20,
                'cachedContentTokenCount' => 5,
                'promptTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 20]],
            ])),
        ], $history);

        $request = new InternalRequest([InternalMessage::user('Hola')]);

        $result = $provider->countTokens($request);

        $this->assertSame(20, $result->inputTokens);
        $this->assertSame('provider', $result->source);
        $this->assertSame(5, $result->cachedTokens);
        $this->assertNotNull($result->details);

        $body = $this->rawBody($history);
        $this->assertSame('/v1beta/models/gemini-2.0-flash:countTokens', $history[0]['request']->getUri()->getPath());
        $this->assertSame('models/gemini-2.0-flash', $body['generateContentRequest']['model']);
        $this->assertSame('Hola', $body['generateContentRequest']['contents'][0]['parts'][0]['text']);
        $this->assertArrayNotHasKey('contents', $body);
    }

    // ── OpenAI ───────────────────────────────────────────────────────────

    public function testOpenAiCountTokensBuildsInstructionsAndInputForTextMessages(): void
    {
        $history = [];
        $provider = $this->openai([
            new Response(200, [], json_encode(['object' => 'response.input_tokens', 'input_tokens' => 11])),
        ], $history);

        $request = new InternalRequest([
            InternalMessage::system('Be terse.'),
            InternalMessage::user('Hola'),
            InternalMessage::assistant('Hi there'),
        ]);

        $result = $provider->countTokens($request);

        $this->assertSame(11, $result->inputTokens);
        $this->assertSame('provider', $result->source);

        $body = $this->rawBody($history);
        $this->assertSame('/v1/responses/input_tokens', $history[0]['request']->getUri()->getPath());
        $this->assertSame('Be terse.', $body['instructions']);
        $this->assertSame([
            ['role' => 'user', 'content' => 'Hola'],
            ['role' => 'assistant', 'content' => 'Hi there'],
        ], $body['input']);
    }

    public function testOpenAiCountTokensFallsBackToLocalEstimateForImageMessageWithoutAnyRequest(): void
    {
        $history = [];
        $provider = $this->openai([], $history);

        $request = new InternalRequest([
            InternalMessage::userWithImage('describe', 'https://example.com/x.png', asUrl: true),
        ]);

        $result = $provider->countTokens($request);

        $this->assertSame('local-estimate', $result->source);
        $this->assertGreaterThan(0, $result->inputTokens);
        $this->assertCount(0, $history);
    }

    // ── Ollama ───────────────────────────────────────────────────────────

    public function testOllamaCountTokensSendsMaxTokensOneAndParsesPromptTokens(): void
    {
        $history = [];
        $provider = $this->ollama([
            new Response(200, [], json_encode([
                'choices' => [['message' => ['content' => 'H'], 'finish_reason' => 'length']],
                'usage' => ['prompt_tokens' => 29, 'completion_tokens' => 1, 'total_tokens' => 30],
            ])),
        ], $history);

        $request = new InternalRequest([InternalMessage::user('Hola, quiero un reembolso de veinte dólares.')]);

        $result = $provider->countTokens($request);

        $this->assertSame(29, $result->inputTokens);
        $this->assertSame('provider', $result->source);

        $body = $this->rawBody($history);
        $this->assertSame(1, $body['max_tokens']);
        $this->assertFalse($body['stream']);
        $this->assertSame('/v1/chat/completions', $history[0]['request']->getUri()->getPath());
    }

    // ── Providers without the interface: no HTTP request ───────────────────

    public function testOpenAiCompatibleServerHasNoCountTokensMethod(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'llama-3'));

        $this->assertNotInstanceOf(\MacroLLM\Contract\TokenCountingProviderInterface::class, $provider);
    }

    public function testCohereHasNoCountTokensMethod(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command'));

        $this->assertNotInstanceOf(\MacroLLM\Contract\TokenCountingProviderInterface::class, $provider);
    }

    // ── MacroLLM::countTokens() orchestration + observability ───────────────

    public function testMacroLlmCountTokensUsesProviderInterfaceWhenAvailable(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['totalTokens' => 7])),
        ]));
        $stack->push(Middleware::history($history));

        $provider = new GeminiProvider(
            new ProviderConfig(apiKey: 'g-test', defaultModel: 'gemini-2.0-flash'),
            httpHandlerFactory: fn () => $stack,
        );

        $events = [];
        $macro = $this->macroWith($provider, 'gemini', $events);

        $result = $macro->countTokens(new InternalRequest([InternalMessage::user('hi')]), 'gemini');

        $this->assertSame(7, $result->inputTokens);
        $this->assertSame('provider', $result->source);
        $this->assertCount(2, $events);
        $this->assertSame('request', $events[0]->type->value);
        $this->assertSame('response', $events[1]->type->value);
        $this->assertSame('count_tokens', $events[0]->context['capability'] ?? null);
    }

    public function testMacroLlmCountTokensFallsBackToLocalEstimateForUnsupportedProvider(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command'));

        $events = [];
        $macro = $this->macroWith($provider, 'cohere', $events);

        $result = $macro->countTokens(new InternalRequest([InternalMessage::user('hola mundo')]), 'cohere');

        $this->assertSame('local-estimate', $result->source);
        $this->assertGreaterThan(0, $result->inputTokens);
        $this->assertSame('response', $events[1]->type->value);
    }

    /** @param  Observation[]  $events */
    private function macroWith(\MacroLLM\Contract\ProviderInterface $provider, string $name, array &$events): \MacroLLM\MacroLLM
    {
        $providers = new ProviderRegistry();
        $providers->register($provider);

        $config = \MacroLLM\Config\Config::fromArray([
            'default' => $name,
            'providers' => [$name => ['api_key' => 'k', 'default_model' => 'm']],
        ]);

        $observer = new CallbackObserver(function (Observation $o) use (&$events): void {
            $events[] = $o;
        });

        return new \MacroLLM\MacroLLM($config, $providers, observer: $observer);
    }

    /**
     * chat() adds the provider's own fields (reasoning_effort, extra_body) after toPayload(). The count must be of
     * the request that is really sent: on Ollama qwen3, reasoning_effort "none" changed the prompt from 23 to 29
     * tokens (measured live 2026-12-28), so a count without it was wrong for the real call.
     */
    public function test_ollama_count_includes_the_provider_fields_chat_sends(): void
    {
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"choices":[{"message":{"role":"assistant","content":"x"},"finish_reason":"length"}],"usage":{"prompt_tokens":29,"completion_tokens":1,"total_tokens":30}}'),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $config = \MacroLLM\Config\Config::fromArray(['default_provider' => 'ollama', 'providers' => ['ollama' => [
            'default_model' => 'qwen3:0.6b', 'base_url' => 'http://ollama.test/v1', 'reasoning_effort' => 'none',
            'extra_body' => ['temperature' => 0],
        ]]]);
        $providers = new \MacroLLM\Registry\ProviderRegistry();
        $providers->register(new \MacroLLM\Provider\OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));
        $tools = new \MacroLLM\Registry\ToolRegistry();
        $llm = new \MacroLLM\MacroLLM($config, $providers, $tools, new \MacroLLM\Registry\SkillRegistry($tools));

        $count = $llm->countTokens(new \MacroLLM\Message\InternalRequest([\MacroLLM\Message\InternalMessage::user('Hola')]));

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('none', $body['reasoning_effort'] ?? null);
        $this->assertSame(0, $body['temperature'] ?? null);
        $this->assertSame(1, $body['max_tokens']);
        $this->assertSame(29, $count->inputTokens);
        $this->assertSame('provider', $count->source);
    }
}
