<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Message\AudioRequest;
use MacroLLM\Message\TranscriptionRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\MacroLLM;
use MacroLLM\Tests\TestCase;

final class MacroLLMOllamaAudioTest extends TestCase
{
    private function buildLLM(array $queue, array &$history = []): MacroLLM
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));
        $tools = new ToolRegistry();

        return new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));
    }

    public function test_transcribe_routes_to_ollama(): void
    {
        $history = [];
        $llm = $this->buildLLM([new Response(200, [], '{"text":"hola"}')], $history);

        $path = tempnam(sys_get_temp_dir(), 'macro-llm-ollama-');
        file_put_contents($path, 'AUDIO');

        try {
            $response = $llm->transcribe(new TranscriptionRequest($path, model: 'lfm3-omni:latest'), provider: 'ollama');
        } finally {
            unlink($path);
        }

        $this->assertSame('hola', $response->text);
        $this->assertCount(1, $history);
    }

    public function test_audio_routes_to_ollama(): void
    {
        $history = [];
        $llm = $this->buildLLM([new Response(200, [], 'WAVBYTES')], $history);

        $response = $llm->audio(new AudioRequest(text: 'Hola', model: 'phonon:40m-es'), provider: 'ollama');

        $this->assertSame('WAVBYTES', $response->content);
        $this->assertCount(1, $history);
    }
}
