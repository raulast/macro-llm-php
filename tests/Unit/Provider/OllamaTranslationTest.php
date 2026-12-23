<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Exception\ProviderRequestException;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\TranslationRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Tests\TestCase;

/**
 * Wire contract for Ollama speech translation, measured live (odd/tasks/ollama-local-support.md L10).
 */
final class OllamaTranslationTest extends TestCase
{
    protected function tearDown(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting(null);
        parent::tearDown();
    }

    /** @param list<Response> $queue @param array<int, mixed> $history */
    private function makeProvider(array $queue, array &$history = [], ?string $apiKey = null, ?int $retries = null): OllamaProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'providers' => ['ollama' => ['api_key' => $apiKey, 'default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1', 'retries' => $retries]],
        ])->provider('ollama');

        return new OllamaProvider($config, httpHandlerFactory: fn () => $stack);
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'macro-llm-ollama-translate-');
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_translate_sends_multipart_with_model_and_file_and_returns_text(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"Good morning"}')], $history);
        $path = $this->tempFile('AUDIO-BYTES');

        try {
            $response = $provider->translate(new TranslationRequest($path, model: 'lfm3-omni:latest'));
        } finally {
            unlink($path);
        }

        $this->assertSame('Good morning', $response->text);

        $request = $history[0]['request'];
        $this->assertSame('/v1/audio/translations', $request->getUri()->getPath());
        $this->assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));

        $body = (string) $request->getBody();
        $this->assertStringContainsString('name="model"', $body);
        $this->assertStringContainsString('lfm3-omni:latest', $body);
        $this->assertStringContainsString('name="file"', $body);
        $this->assertStringContainsString('AUDIO-BYTES', $body);
        $this->assertStringNotContainsString('name="language"', $body);
        $this->assertStringNotContainsString('name="to_language"', $body);
    }

    public function test_translate_falls_back_to_default_model(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history);
        $path = $this->tempFile('AUDIO');

        try {
            $provider->translate(new TranslationRequest($path));
        } finally {
            unlink($path);
        }

        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('lfm3-omni:latest', $body);
    }

    public function test_translate_sends_optional_language_and_to_language(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history);
        $path = $this->tempFile('AUDIO');

        try {
            $provider->translate(new TranslationRequest($path, toLanguage: 'fr', language: 'es'));
        } finally {
            unlink($path);
        }

        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('name="language"', $body);
        $this->assertStringContainsString('name="to_language"', $body);
        $this->assertStringContainsString('fr', $body);
        $this->assertStringContainsString('es', $body);
    }

    public function test_no_authorization_header_when_api_key_is_null(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history, apiKey: null);
        $path = $this->tempFile('AUDIO');

        try {
            $provider->translate(new TranslationRequest($path));
        } finally {
            unlink($path);
        }

        $this->assertSame('', $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_400_from_server_propagates_as_provider_request_exception(): void
    {
        $provider = $this->makeProvider([new Response(400, [], '{"error":"bad request"}')]);
        $path = $this->tempFile('AUDIO');

        try {
            $this->expectException(ProviderRequestException::class);
            $provider->translate(new TranslationRequest($path));
        } finally {
            unlink($path);
        }
    }

    public function test_translate_from_base64_sends_bytes_filename_and_content_type(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"Bonjour"}')], $history);
        $media = MediaFile::fromBase64(base64_encode('AUDIO-BYTES'), 'audio/wav');

        $response = $provider->translate(TranslationRequest::from($media, toLanguage: 'fr'));

        $this->assertSame('Bonjour', $response->text);
        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('name="file"', $body);
        $this->assertStringContainsString('filename="file.wav"', $body);
        $this->assertStringContainsString('AUDIO-BYTES', $body);
        $this->assertStringContainsString('Content-Type: audio/wav', $body);
        $this->assertStringContainsString('name="to_language"', $body);
    }

    public function test_translate_from_url_fetches_once_even_when_provider_call_is_retried(): void
    {
        $fetchHistory = [];
        $fetchStack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'audio/wav'], 'URL-AUDIO-BYTES')]));
        $fetchStack->push(Middleware::history($fetchHistory));
        MediaFile::setHttpHandlerFactoryForTesting(fn () => $fetchStack);

        $history = [];
        $provider = $this->makeProvider(
            [new Response(503, [], ''), new Response(200, [], '{"text":"Bonjour"}')],
            $history,
            retries: 1,
        );

        $response = $provider->translate(TranslationRequest::from('http://files.test/a.wav', toLanguage: 'fr'));

        $this->assertSame('Bonjour', $response->text);
        $this->assertCount(2, $history, 'the configured retry must reach the provider transport');
        $this->assertCount(1, $fetchHistory, 'the URL must be fetched exactly once regardless of provider retries');
        foreach ($history as $entry) {
            $this->assertStringContainsString('URL-AUDIO-BYTES', (string) $entry['request']->getBody());
        }
    }

    public function test_translate_to_language_still_sent_only_when_set(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history);
        $media = MediaFile::fromBase64(base64_encode('AUDIO'), 'audio/wav');

        $provider->translate(TranslationRequest::from($media));

        $body = (string) $history[0]['request']->getBody();
        $this->assertStringNotContainsString('name="to_language"', $body);
    }
}
