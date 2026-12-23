<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Exception\ProviderRequestException;
use MacroLLM\Exception\UnsupportedAudioFormatException;
use MacroLLM\Message\AudioRequest;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\TranscriptionRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Tests\TestCase;

/**
 * Wire contract for Ollama audio, measured live (odd/tasks/ollama-local-support.md L8).
 */
final class OllamaAudioProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting(null);
        parent::tearDown();
    }

    /** @param list<Response> $queue @param array<int, mixed> $history */
    private function makeProvider(array $queue, array &$history = [], ?string $apiKey = null): OllamaProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'providers' => ['ollama' => ['api_key' => $apiKey, 'default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1']],
        ])->provider('ollama');

        return new OllamaProvider($config, httpHandlerFactory: fn () => $stack);
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'macro-llm-ollama-audio-');
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_transcribe_sends_multipart_with_model_and_file_and_returns_text(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"hola mundo"}')], $history);
        $path = $this->tempFile('AUDIO-BYTES');

        try {
            $response = $provider->transcribe(new TranscriptionRequest($path, model: 'lfm3-omni:latest'));
        } finally {
            unlink($path);
        }

        $this->assertSame('hola mundo', $response->text);

        $request = $history[0]['request'];
        $this->assertSame('/v1/audio/transcriptions', $request->getUri()->getPath());
        $this->assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));

        $body = (string) $request->getBody();
        $this->assertStringContainsString('name="model"', $body);
        $this->assertStringContainsString('lfm3-omni:latest', $body);
        $this->assertStringContainsString('name="file"', $body);
        $this->assertStringContainsString('AUDIO-BYTES', $body);
        $this->assertStringNotContainsString('whisper-1', $body);
    }

    public function test_transcribe_falls_back_to_default_model_not_whisper(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history);
        $path = $this->tempFile('AUDIO');

        try {
            $provider->transcribe(new TranscriptionRequest($path));
        } finally {
            unlink($path);
        }

        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('lfm3-omni:latest', $body);
        $this->assertStringNotContainsString('whisper-1', $body);
    }

    public function test_transcribe_sends_optional_language(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"x"}')], $history);
        $path = $this->tempFile('AUDIO');

        try {
            $provider->transcribe(new TranscriptionRequest($path, language: 'es'));
        } finally {
            unlink($path);
        }

        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('name="language"', $body);
        $this->assertStringContainsString('es', $body);
    }

    public function test_transcribe_from_base64_sends_bytes_filename_and_content_type(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"hola"}')], $history);
        $media = MediaFile::fromBase64(base64_encode('AUDIO-BYTES'), 'audio/wav');

        $response = $provider->transcribe(TranscriptionRequest::from($media, model: 'lfm3-omni:latest'));

        $this->assertSame('hola', $response->text);
        $request = $history[0]['request'];
        $body = (string) $request->getBody();
        $this->assertStringContainsString('name="file"', $body);
        $this->assertStringContainsString('filename="file.wav"', $body);
        $this->assertStringContainsString('AUDIO-BYTES', $body);
        $this->assertStringContainsString('Content-Type: audio/wav', $body);
    }

    public function test_transcribe_from_url_fetches_once_and_sends_bytes(): void
    {
        $fetchHistory = [];
        $fetchStack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'audio/wav'], 'URL-AUDIO-BYTES')]));
        $fetchStack->push(Middleware::history($fetchHistory));
        MediaFile::setHttpHandlerFactoryForTesting(fn () => $fetchStack);

        $history = [];
        $provider = $this->makeProvider([new Response(200, [], '{"text":"hola"}')], $history);

        $response = $provider->transcribe(TranscriptionRequest::from('http://files.test/a.wav', model: 'lfm3-omni:latest'));

        $this->assertSame('hola', $response->text);
        $this->assertCount(1, $fetchHistory, 'the URL must be fetched exactly once');
        $body = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('URL-AUDIO-BYTES', $body);
        $this->assertStringContainsString('filename="a.wav"', $body);
    }

    public function test_synthesize_sends_json_with_model_no_default_voice(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, ['Content-Type' => 'audio/wav'], 'RIFFWAVE')], $history);

        $response = $provider->synthesize(new AudioRequest('Hola', model: 'phonon:40m-es'));

        $request = $history[0]['request'];
        $this->assertSame('/v1/audio/speech', $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('phonon:40m-es', $body['model']);
        $this->assertSame('Hola', $body['input']);
        $this->assertArrayNotHasKey('voice', $body);
        $this->assertSame('RIFFWAVE', $response->content);
        $this->assertSame('wav', $response->format);
    }

    public function test_synthesize_falls_back_to_default_model_not_tts1(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'WAV')], $history);
        $provider->synthesize(new AudioRequest('Hola'));

        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('lfm3-omni:latest', $body['model']);
    }

    public function test_synthesize_sends_voice_only_when_set(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'WAV')], $history);
        $provider->synthesize(new AudioRequest('Hola', voice: 'Ximena', model: 'phonon:40m-es'));

        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Ximena', $body['voice']);
    }

    public function test_synthesize_sends_instructions_only_when_set(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'WAV')], $history);
        $provider->synthesize(new AudioRequest('Hola', model: 'phonon:40m-es'));

        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('instructions', $body);
    }

    public function test_synthesize_wav_format_sends_response_format_and_reports_wav(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'RIFFWAVE')], $history);

        $response = $provider->synthesize(new AudioRequest('Hola', model: 'phonon:40m-es', format: 'wav'));

        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('wav', $body['response_format']);
        $this->assertSame('wav', $response->format);
    }

    public function test_synthesize_pcm_format_sends_response_format_and_reports_pcm(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'PCMBYTES')], $history);

        $response = $provider->synthesize(new AudioRequest('Hola', model: 'phonon:40m-es', format: 'pcm'));

        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('pcm', $body['response_format']);
        $this->assertSame('pcm', $response->format);
    }

    public function test_synthesize_rejects_mp3_format_before_sending_anything(): void
    {
        $history = [];
        $provider = $this->makeProvider([], $history);

        try {
            $provider->synthesize(new AudioRequest('Hola', model: 'phonon:40m-es', format: 'mp3'));
            $this->fail('Expected UnsupportedAudioFormatException.');
        } catch (UnsupportedAudioFormatException $e) {
            $this->assertStringContainsString('mp3', $e->getMessage());
            $this->assertStringContainsString('wav', $e->getMessage());
            $this->assertStringContainsString('pcm', $e->getMessage());
        }

        $this->assertCount(0, $history);
    }

    public function test_no_authorization_header_when_api_key_is_null(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], 'WAV')], $history, apiKey: null);
        $provider->synthesize(new AudioRequest('Hola'));

        $this->assertSame('', $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_400_from_server_propagates_as_provider_request_exception(): void
    {
        $provider = $this->makeProvider([new Response(400, [], '{"error":"voice not found"}')]);

        $this->expectException(ProviderRequestException::class);
        $provider->synthesize(new AudioRequest('Hola', voice: 'alloy', model: 'phonon:40m-es'));
    }
}
